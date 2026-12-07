<?php

namespace Tests\Feature\Saving;

use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use App\Saving\ArtworkForm;
use App\Saving\PageForm;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * Saving a piece or a page while the queue finishes one of its photographs
 * (App\Saving\RecordSaver, App\Support\ReadCommittedTransaction).
 *
 * A save reads the record's photographs first (the rules: which photographs
 * are its own) and changes them after (their descriptions, their order).
 * The queue worker writes the same rows from outside any save: the attempt
 * it is on, then the sizes it made. At REPEATABLE READ the save's first
 * plain read fixes a snapshot, and MariaDB 11.6 and later
 * (innodb_snapshot_isolation) refuse to lock or change a row that was
 * committed after it: error 1020, "Record has changed since last read in
 * table 'photographs'". The save was undone and answered 500. In the studio
 * that is a photograph added and then described or moved in the seconds
 * while it says "Preparing…".
 *
 * Here the queue is a second database connection that writes the
 * photograph right after the save's first plain read, the moment the
 * snapshot is taken, so the order is exact without two processes. Without
 * READ COMMITTED each of these tests fails with error 1020 on MariaDB 11.6
 * or later; on older MariaDB and on MySQL the snapshot is not checked and
 * they pass either way.
 *
 * The save must be the outermost transaction and its data committed, for
 * the other connection to see it, so these tests do not run inside the
 * usual test transaction and empty the tables they used afterwards.
 */
class SaveWhilePhotoSizesAreMadeTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private const THE_QUEUE = 'the_queue';

    /** @var list<string> */
    private array $emptyBefore = [];

    private bool $written = false;

    /**
     * @return list<string>
     */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();

        // Only this database's tables: the listing otherwise names those
        // of every database the account can see.
        foreach (Schema::getTableListing(DB::connection()->getDatabaseName(), schemaQualified: false) as $table) {
            if ($table !== 'migrations' && ! DB::table($table)->exists()) {
                $this->emptyBefore[] = $table;
            }
        }

        foreach (['users', 'artworks', 'pages', 'photographs'] as $table) {
            $this->assertContains($table, $this->emptyBefore, "These tests commit their data and expect to start with no {$table}.");
        }

        config(['database.connections.'.self::THE_QUEUE => config('database.connections.'.config('database.default'))]);
    }

    protected function tearDown(): void
    {
        DB::purge(self::THE_QUEUE);

        Schema::withoutForeignKeyConstraints(function (): void {
            foreach ($this->emptyBefore as $table) {
                DB::table($table)->delete();
            }
        });

        parent::tearDown();
    }

    public function test_a_piece_is_saved_while_the_queue_finishes_one_of_its_photographs(): void
    {
        $editor = User::factory()->editor()->create();
        $piece = Artwork::factory()->create();
        $first = Photograph::factory()->for($piece)->create(['position' => 0]);
        $second = Photograph::factory()->for($piece)->create(['position' => 1]);

        // She describes the second photograph and moves it to the front.
        $values = app(ArtworkForm::class)->values($piece);
        $values['photos'] = [
            ['id' => $second->id, 'label' => 'Front', 'alt_text' => 'A heron at first light', 'replaces' => null],
            ['id' => $first->id, 'label' => '', 'alt_text' => '', 'replaces' => null],
        ];

        $this->finishSizesAfterTheFirstPlainRead($second);
        $response = $this->actingAs($editor)->putJson("/studio/artwork/{$piece->id}", [
            'save_id' => (string) Str::uuid(), 'lock_version' => $piece->lock_version, 'values' => $values,
        ]);

        $this->assertTrue($this->written, 'The queue did not write the photograph during the save.');
        $response->assertOk()->assertJsonPath('outcome', 'saved');

        $second->refresh();
        $this->assertSame('A heron at first light', $second->alt_text);
        $this->assertSame('Front', $second->label);
        $this->assertSame([$second->id, $first->id], Photograph::query()->of($piece)->inOrder()->pluck('id')->all());
        // What the queue wrote is kept, not overwritten by the save.
        $this->assertSame(SizesState::Ready, $second->sizes_state);
        $this->assertSame(1, $second->sizes_attempts);
    }

    public function test_a_page_is_saved_while_the_queue_finishes_one_of_its_pictures(): void
    {
        $editor = User::factory()->editor()->create();
        $page = Page::factory()->create(['body' => '<p>Before the picture.</p>']);
        $picture = Photograph::factory()->forPage($page)->create();

        $values = app(PageForm::class)->values($page);
        $values['body'] = '<p>Before the picture.</p><figure data-photo="'.$picture->id.'"></figure>';
        $values['pictures'] = [['id' => $picture->id, 'alt_text' => 'A drawn circle on green']];

        $this->finishSizesAfterTheFirstPlainRead($picture);
        $response = $this->actingAs($editor)->putJson("/studio/pages/{$page->id}", [
            'save_id' => (string) Str::uuid(), 'lock_version' => $page->lock_version, 'values' => $values,
        ]);

        $this->assertTrue($this->written, 'The queue did not write the picture during the save.');
        $response->assertOk()->assertJsonPath('outcome', 'saved');

        $picture->refresh();
        $this->assertSame('A drawn circle on green', $picture->alt_text);
        $this->assertSame(SizesState::Ready, $picture->sizes_state);
        $this->assertSame(1, $picture->sizes_attempts);
    }

    public function test_changes_are_discarded_while_the_queue_finishes_a_photograph_added_since_the_last_save(): void
    {
        $editor = User::factory()->editor()->create();
        $piece = Artwork::factory()->published()->create();
        Photograph::factory()->for($piece)->ready()->create(['position' => 0]);
        $added = Photograph::factory()->for($piece)->staged()->create(['position' => 1]);

        $this->finishSizesAfterTheFirstPlainRead($added);
        $response = $this->actingAs($editor)->postJson("/studio/artwork/{$piece->id}/discard", [
            'save_id' => (string) Str::uuid(), 'lock_version' => $piece->lock_version,
        ]);

        $this->assertTrue($this->written, 'The queue did not write the photograph while the changes were discarded.');
        $response->assertOk()->assertJsonPath('outcome', 'saved');

        // Removed, still recoverable, with what the queue wrote.
        $added = Photograph::withTrashed()->findOrFail($added->id);
        $this->assertTrue($added->trashed());
        $this->assertSame(SizesState::Ready, $added->sizes_state);
    }

    /**
     * Once a transaction on the default connection has made its first plain
     * (not locking) read, the queue writes the photograph as the job does
     * when its sizes are made, and commits.
     */
    private function finishSizesAfterTheFirstPlainRead(Photograph $photo): void
    {
        $default = DB::connection()->getName();

        DB::listen(function (QueryExecuted $query) use ($default, $photo): void {
            if ($this->written
                || $query->connectionName !== $default
                || $query->connection->transactionLevel() === 0
                || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')
                || str_contains(strtolower($query->sql), 'for update')) {
                return;
            }

            $this->written = true;

            DB::connection(self::THE_QUEUE)->table('photographs')->where('id', $photo->id)->update([
                'sizes_attempts' => 1,
                'sizes_state' => SizesState::Ready->value,
                'sizes_generated_at' => now(),
            ]);
        });
    }
}
