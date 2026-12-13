<?php

namespace Tests\Feature\Photos;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Shop\CommitsItsData;
use Tests\TestCase;

/**
 * The migration that gives a photograph its side for "Turn it over"
 * (D-297) adds a column and fills it once by the rule the home page used
 * until then (D-131): the photograph labelled "Reverse", and the one
 * labelled "Front" or else the first of the others. A piece gets both
 * sides or neither, and no label is changed.
 */
class PhotoFaceMigrationTest extends TestCase
{
    use CommitsItsData;
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_12_100000_add_face_to_photographs.php';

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

        $this->setUpCommittedData(['artworks', 'photographs', 'categories']);
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate', ['--force' => true]);
        $this->tearDownCommittedData();

        parent::tearDown();
    }

    /**
     * Rolling back by path undoes only what the last batch holds, and an
     * earlier test that ran a migration again leaves that batch to
     * itself. So this one is put in a batch of its own first.
     */
    private function rollBackTheMigration(): void
    {
        DB::table('migrations')
            ->where('migration', basename(self::MIGRATION, '.php'))
            ->update(['batch' => (int) DB::table('migrations')->max('batch') + 1]);

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]), Artisan::output());
    }

    public function test_pieces_shown_by_their_reverse_label_keep_their_two_sides_and_no_label_changes(): void
    {
        $this->rollBackTheMigration();
        $this->assertFalse(Schema::hasColumn('photographs', 'face'));

        $category = DB::table('categories')->insertGetId(['name' => 'Stones', 'singular' => 'Stone', 'slug' => 'stones']);
        $serial = 0;
        $piece = function (string $title, array $labels, array $removed = []) use ($category, &$serial): array {
            $id = DB::table('artworks')->insertGetId(['category_id' => $category, 'title' => $title, 'created_at' => now(), 'updated_at' => now()]);
            $photos = [];

            foreach ($labels as $at => $label) {
                $serial++;
                $photos[] = DB::table('photographs')->insertGetId([
                    'artwork_id' => $id, 'label' => $label, 'alt_text' => $title, 'position' => $at,
                    'source_path' => "test/face-{$serial}.jpg", 'original_name' => "face-{$serial}.jpg", 'mime_type' => 'image/jpeg',
                    'byte_size' => 1000, 'checksum_sha256' => hash('sha256', (string) $serial), 'width' => 10, 'height' => 10,
                    'public_token' => substr(hash('sha256', "token-{$serial}"), 0, 32),
                    'deleted_at' => in_array($at, $removed, true) ? now() : null,
                ]);
            }

            return $photos;
        };

        // The front by its label, wherever it is in the list.
        $named = $piece('Named', ['Detail', ' reverse ', 'FRONT']);
        // No "Front": the first of the others.
        $guessed = $piece('Guessed', ['Reverse', null, 'Detail']);
        // A reverse and nothing else: no pair, so no side.
        $alone = $piece('Alone', ['Reverse']);
        // No reverse: nothing, whatever is labelled "Front".
        $plain = $piece('Plain', ['Front', 'Detail']);
        // A removed photograph is no side.
        $removed = $piece('Removed', ['Front', 'Reverse'], removed: [1]);

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        $faces = fn (array $ids): array => array_map(fn (int $id) => DB::table('photographs')->where('id', $id)->value('face'), $ids);

        $this->assertSame([null, 'reverse', 'front'], $faces($named));
        $this->assertSame(['reverse', 'front', null], $faces($guessed));
        $this->assertSame([null], $faces($alone));
        $this->assertSame([null, null], $faces($plain));
        $this->assertSame([null, null], $faces($removed));

        $this->assertSame(['Detail', ' reverse ', 'FRONT'], array_map(fn (int $id) => DB::table('photographs')->where('id', $id)->value('label'), $named));
    }
}
