<?php

namespace Tests\Feature\Catalog;

use App\Models\Artwork;
use App\Models\Exceptions\StaleVersionException;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LockVersionTest extends TestCase
{
    use RefreshDatabase;

    private function storedVersion(Artwork $artwork): int
    {
        return (int) DB::table('artworks')->where('id', $artwork->id)->value('lock_version');
    }

    public function test_every_persisted_change_adds_one(): void
    {
        $artwork = Artwork::factory()->create();
        $this->assertSame(0, $artwork->lock_version);

        $artwork->title = 'One';
        $artwork->save();
        $this->assertSame(1, $artwork->lock_version, 'in memory');
        $this->assertSame(1, $this->storedVersion($artwork), 'in the database');

        $artwork->summary = 'Two';
        $artwork->save();
        $this->assertSame(2, $this->storedVersion($artwork));

        $artwork->publish();
        $this->assertSame(3, $this->storedVersion($artwork));
        $this->assertSame(3, $artwork->lock_version);
    }

    public function test_a_save_that_changes_nothing_does_not_add_one(): void
    {
        $artwork = Artwork::factory()->create();

        $artwork->save();
        $artwork->title = $artwork->title;
        $artwork->save();

        $this->assertSame(0, $this->storedVersion($artwork));
    }

    public function test_trashing_and_restoring_add_one_each(): void
    {
        $artwork = Artwork::factory()->create();

        $artwork->delete();
        $this->assertSame(1, $this->storedVersion($artwork));
        $this->assertSame(1, $artwork->lock_version);

        $artwork->restore();
        $this->assertSame(2, $this->storedVersion($artwork));
    }

    public function test_a_save_with_the_current_version_goes_through(): void
    {
        $artwork = Artwork::factory()->create();

        $artwork->title = 'Changed';
        $this->assertTrue($artwork->saveIfVersion(0));

        $this->assertSame('Changed', $artwork->fresh()->title);
        $this->assertSame(1, $artwork->lock_version);
        $this->assertSame(1, $this->storedVersion($artwork));

        $artwork->title = 'Changed again';
        $artwork->saveIfVersion(1);
        $this->assertSame(2, $this->storedVersion($artwork));
    }

    public function test_a_save_with_an_old_version_is_refused_and_writes_nothing(): void
    {
        $artwork = Artwork::factory()->create(['title' => 'Start']);

        // Another tab saves first.
        $other = Artwork::findOrFail($artwork->id);
        $other->title = 'From the other tab';
        $other->save();

        // This editor started from version 0.
        $artwork = Artwork::findOrFail($artwork->id);
        $artwork->title = 'My version';

        try {
            $artwork->saveIfVersion(0);
            $this->fail('A stale save was accepted.');
        } catch (StaleVersionException $e) {
            $this->assertSame(0, $e->expectedVersion);
            $this->assertTrue($e->model->is($artwork));
        }

        $stored = DB::table('artworks')->where('id', $artwork->id)->first();
        $this->assertSame('From the other tab', $stored->title);
        $this->assertSame(1, $stored->lock_version);
    }

    public function test_the_check_is_part_of_the_update_not_a_read_beforehand(): void
    {
        // The model in memory still believes the version is 0, but the row has
        // moved on behind its back (a second request between read and write).
        // A read-then-compare in PHP would let this through; the conditional
        // UPDATE must not.
        $artwork = Artwork::factory()->create(['title' => 'Start']);
        DB::table('artworks')->where('id', $artwork->id)->update(['lock_version' => 7, 'title' => 'Moved on']);

        $artwork->title = 'Mine';

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        try {
            $artwork->saveIfVersion($artwork->lock_version);
            $this->fail('A stale save was accepted.');
        } catch (StaleVersionException) {
            // expected
        }

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'select'))), 'no read happened before the write');
        $this->assertSame('Moved on', DB::table('artworks')->where('id', $artwork->id)->value('title'));
        $update = collect($queries)->first(fn (string $sql) => str_starts_with($sql, 'update'));
        $this->assertStringContainsString('`lock_version` = ?', (string) $update);
        $this->assertStringContainsString('`lock_version` + 1', (string) $update);
    }

    public function test_asking_about_an_unchanged_record_still_checks_the_version(): void
    {
        $artwork = Artwork::factory()->create();
        $this->assertTrue($artwork->saveIfVersion(0));

        DB::table('artworks')->where('id', $artwork->id)->update(['lock_version' => 4]);

        $this->expectException(StaleVersionException::class);
        $artwork->saveIfVersion(0);
    }

    public function test_the_guard_does_not_linger_after_a_refusal(): void
    {
        $artwork = Artwork::factory()->create();
        DB::table('artworks')->where('id', $artwork->id)->update(['lock_version' => 3]);
        $artwork = Artwork::findOrFail($artwork->id);
        $artwork->title = 'Try';

        try {
            $artwork->saveIfVersion(0);
        } catch (StaleVersionException) {
            // expected
        }

        $artwork->save();

        $this->assertSame('Try', $artwork->fresh()->title);
        $this->assertSame(4, $this->storedVersion($artwork));
    }

    public function test_publishing_can_be_made_conditional_too(): void
    {
        $artwork = Artwork::factory()->create();
        DB::table('artworks')->where('id', $artwork->id)->update(['lock_version' => 2]);
        $stale = Artwork::findOrFail($artwork->id);

        $this->expectException(StaleVersionException::class);
        try {
            $stale->publish(ifVersion: 1);
        } finally {
            $this->assertNull($artwork->fresh()->slug);
        }
    }

    public function test_pages_have_the_same_mechanism(): void
    {
        $page = Page::factory()->create();
        $page->intro = 'Hello';
        $page->save();
        $this->assertSame(1, $page->lock_version);

        $page->intro = 'Again';
        $this->expectException(StaleVersionException::class);
        $page->saveIfVersion(0);
    }
}
