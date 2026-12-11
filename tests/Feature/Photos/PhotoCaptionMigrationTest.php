<?php

namespace Tests\Feature\Photos;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Shop\CommitsItsData;
use Tests\TestCase;

/**
 * The migration that gives a photograph a public caption (D-241, AU-17)
 * only adds a column: every photograph from before keeps its working label
 * exactly, and starts without a caption. No label is copied into one.
 */
class PhotoCaptionMigrationTest extends TestCase
{
    use CommitsItsData;
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_11_100000_add_caption_to_photographs.php';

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

    public function test_the_caption_is_added_beside_the_label_and_existing_photographs_are_left_as_they_were(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasColumn('photographs', 'caption'));

        // Photographs from before the caption: labelled in her own words,
        // in one case not at all.
        $category = DB::table('categories')->insertGetId(['name' => 'Stones', 'singular' => 'Stone', 'slug' => 'stones']);
        $piece = DB::table('artworks')->insertGetId([
            'category_id' => $category, 'title' => 'Heron', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $labels = ['Alternate view', ' crop 2, retake ', 'Reverse', null];
        $photos = [];

        foreach ($labels as $at => $label) {
            $photos[] = DB::table('photographs')->insertGetId([
                'artwork_id' => $piece, 'label' => $label, 'alt_text' => 'A heron', 'position' => $at,
                'source_path' => "test/heron-{$at}.jpg", 'original_name' => "heron-{$at}.jpg", 'mime_type' => 'image/jpeg',
                'byte_size' => 1000, 'checksum_sha256' => str_repeat((string) $at, 64), 'width' => 10, 'height' => 10,
                'public_token' => str_repeat((string) $at, 32),
            ]);
        }

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        $this->assertTrue(Schema::hasColumn('photographs', 'caption'));
        $rows = DB::table('photographs')->whereIn('id', $photos)->orderBy('position')->get();
        $this->assertSame($labels, $rows->pluck('label')->all(), 'every label exactly as it was, spaces and all');
        $this->assertSame([null, null, null, null], $rows->pluck('caption')->all(), 'no label became a caption');
        $this->assertSame(['A heron'], $rows->pluck('alt_text')->unique()->values()->all());

        // Taking it back loses only the captions; the labels stay.
        DB::table('photographs')->where('id', $photos[0])->update(['caption' => 'The heron, from the front']);
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]), Artisan::output());
        $this->assertSame($labels, DB::table('photographs')->whereIn('id', $photos)->orderBy('position')->pluck('label')->all());
    }
}
