<?php

namespace Tests\Feature\Atelier;

use App\Atelier\CatalogImport;
use App\Enums\ActivityAction;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Enums\SalesMethod;
use App\Enums\SizesState;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\DerivativeStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * `php artisan atelier:import` over the shared example packages: each row
 * of the table in docs/plans/atelier-catalog-sync.md, a second run after
 * a stop, an older package, a used package id, the wrong site, a photo
 * that cannot be prepared, and a save in the studio in the middle.
 */
class AtelierImportTest extends AtelierTestCase
{
    private const STONE_FRONT = 'f78a31622471a663f04e41d6afa6c52ed68e97ad073422a116258d3fb52812fb';

    public function test_the_first_package_makes_its_pieces_as_drafts_with_their_photos(): void
    {
        [$code, $output] = $this->import(self::example('good/first'));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('This site is: development', $output);
        $this->assertStringContainsString('4 made as drafts, complete', $output);
        $this->assertSame(4, Artwork::query()->count());

        $stone = $this->piece('ART-0001');
        $this->assertNotNull($stone);
        $this->assertSame('Example stone', $stone->title);
        $this->assertSame(ListingStatus::Draft, $stone->status);
        $this->assertNull($stone->slug);
        $this->assertNull($stone->published_at);
        $this->assertNull($stone->last_save_id);
        $this->assertSame(Availability::NotForSale, $stone->availability);
        $this->assertSame(SalesMethod::DisplayOnly, $stone->sales_method);
        $this->assertNull($stone->price_cents);
        $this->assertFalse($stone->is_featured);
        $this->assertSame('stones', $stone->category?->slug);
        $this->assertEqualsCanonicalizing(['landscapes', 'whimsy'], $stone->subjects->pluck('slug')->all());

        $photos = $stone->photographs()->get();
        $this->assertSame(['IMG-0001.jpg', 'IMG-0002.jpg'], $photos->pluck('original_name')->all());
        $this->assertSame([0, 1], $photos->pluck('position')->all());

        foreach ($photos as $photo) {
            $this->assertSame(PhotoState::Live, $photo->state);
            $this->assertSame(SizesState::Ready, $photo->sizes_state);
            $this->assertTrue(app(DerivativeStore::class)->complete($photo));
            $this->assertStringStartsWith((string) $stone->source_ref.'/', (string) $photo->source_ref);
            $this->assertNotSame('', (string) $photo->alt_text);
            $this->assertNull($photo->label);
            $this->assertSame($photo->checksum_sha256, hash('sha256', (string) Storage::disk('originals')->get($photo->source_path)));
        }

        // Nothing it brings is public.
        $this->assertSame([], Storage::disk('public')->allFiles());

        // One photo on two pieces: one file in the package, two photographs here.
        $left = $this->piece('ART-0002')?->photographs()->sole();
        $right = $this->piece('ART-0003')?->photographs()->sole();
        $this->assertSame($left?->checksum_sha256, $right?->checksum_sha256);
        $this->assertNotSame($left?->source_path, $right?->source_path);
        $this->assertNotSame($left?->source_ref, $right?->source_ref);

        // The log says what was made, by number, without a text of it.
        $log = ActivityLogEntry::query()->where('action', ActivityAction::Created)->pluck('summary')->all();
        $this->assertCount(4, $log);
        $this->assertContains('ART-0001, from Atelier Catalog', $log);

        // The kept copy and the record.
        $this->assertSame(
            file_get_contents(self::example('good/first/catalog.json')),
            Storage::disk('local')->get('atelier/packages/'.self::FIRST.'/catalog.json'),
        );
        $kept = $this->kept(self::FIRST);
        $this->assertSame('development', $kept['site']);
        $this->assertSame(hash_file('sha256', self::example('good/first/catalog.json')), $kept['catalog_sha256']);
        $this->assertNotNull($kept['finished_at']);
        $this->assertCount(4, $kept['pieces']);
        $this->assertSame('complete', $this->recorded(self::FIRST, 'ART-0001')['outcome']);
        $this->assertSame('complete', $this->recorded(self::FIRST, 'ART-0001')['changed']['state']);
    }

    public function test_a_description_becomes_escaped_paragraphs(): void
    {
        $this->assertSame('<p>One &amp; &lt;b&gt;two&lt;/b&gt;<br>three</p><p>Four</p>', CatalogImport::html("One & <b>two</b>\nthree\n\n\nFour"));
        $this->assertNull(CatalogImport::html(null));

        $folder = $this->changed('good/first', function (array $catalog): array {
            $catalog['pieces'][0]['description'] = "  A <script>alert(1)</script> & more.\nSecond line.\n\nSecond paragraph.  ";

            return $catalog;
        });

        $this->assertSame(0, $this->import($folder)[0]);
        $this->assertSame(
            // As the site's sanitizer writes a line break.
            '<p>A &lt;script&gt;alert(1)&lt;/script&gt; &amp; more.<br />Second line.</p><p>Second paragraph.</p>',
            $this->piece('ART-0001')?->description,
        );
    }

    public function test_a_dry_run_writes_nothing_and_says_what_would_happen(): void
    {
        $before = $this->counts();
        [$code, $output] = $this->import(self::example('good/first'), ['--dry-run' => true]);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Would be made as drafts: 4', $output);
        $this->assertStringContainsString('Dry run: nothing was written.', $output);
        $this->assertSame($before, $this->counts());
        $this->assertFalse(Storage::disk('local')->exists('atelier/packages/'.self::FIRST));
    }

    public function test_bringing_the_same_package_in_again_changes_nothing(): void
    {
        $this->import(self::example('good/first'));
        $before = $this->counts();
        $versions = Artwork::query()->orderBy('id')->pluck('lock_version', 'id')->all();
        $tokens = Photograph::query()->orderBy('id')->pluck('public_token', 'id')->all();

        [$code, $output] = $this->import(self::example('good/first'));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('4 untouched drafts made to match, complete', $output);
        $this->assertSame($before, $this->counts());
        $this->assertSame($versions, Artwork::query()->orderBy('id')->pluck('lock_version', 'id')->all());
        $this->assertSame($tokens, Photograph::query()->orderBy('id')->pluck('public_token', 'id')->all());
        $this->assertSame(2, $this->kept(self::FIRST)['runs']);
    }

    public function test_a_later_package_makes_untouched_drafts_match_it(): void
    {
        $this->import(self::example('good/first'));
        $stone = $this->piece('ART-0001');
        $version = $stone?->lock_version;
        $pairVersion = $this->piece('ART-0002')?->lock_version;
        $removed = $stone?->photographs()->where('original_name', 'IMG-0001.jpg')->sole();

        [$code, $output] = $this->import(self::example('good/later'));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('1 made as drafts, complete', $output);
        $this->assertStringContainsString('3 untouched drafts made to match, complete', $output);
        $this->assertStringContainsString('not in this one (left alone): 1', $output);
        $this->assertStringContainsString('ART-0005', $output);

        $stone = $this->piece('ART-0001');
        $this->assertSame('Example stone, renamed', $stone?->title);
        $this->assertNull($stone->summary);
        $this->assertNull($stone->last_save_id);
        $this->assertGreaterThan($version, $stone->lock_version);

        // Photo 1 is among the removed photos, to be had back; nothing of it is deleted.
        $removed = Photograph::withTrashed()->findOrFail($removed?->id);
        $this->assertTrue($removed->trashed());
        $this->assertTrue(Storage::disk('originals')->exists($removed->source_path));
        $this->assertSame(['IMG-0002.jpg', 'IMG-0006.webp'], $stone->photographs()->pluck('original_name')->all());
        $this->assertSame([0, 1], $stone->photographs()->pluck('position')->all());

        // The pair did not change, so its version did not move.
        $this->assertSame($pairVersion, $this->piece('ART-0002')?->lock_version);

        // Piece 5 is not in the package: left as it was, and recorded.
        $this->assertSame('Étude “Über” 🎨', $this->piece('ART-0005')?->title);
        $this->assertSame('ART-0005', $this->kept(self::LATER)['not_in_package'][0]['number']);

        // The newcomer's photo is the file that was photo 1: a photograph of its own.
        $newcomer = $this->piece('ART-0006')?->photographs()->sole();
        $this->assertSame(self::STONE_FRONT, $newcomer?->checksum_sha256);
        $this->assertNotSame($removed->source_path, $newcomer->source_path);
    }

    public function test_a_photo_removed_by_one_package_comes_back_with_the_next_that_lists_it(): void
    {
        $this->import(self::example('good/first'));
        $this->import(self::example('good/later'));

        $again = $this->changed('good/first', function (array $catalog): array {
            $catalog['made_at'] = '2026-01-03T10:00:00Z';

            return $catalog;
        });

        [$code, $output] = $this->import($again);

        $this->assertSame(0, $code, $output);
        $stone = $this->piece('ART-0001');
        $this->assertSame(['IMG-0001.jpg', 'IMG-0002.jpg'], $stone?->photographs()->pluck('original_name')->all());
        $this->assertSame(1, Photograph::withTrashed()->where('artwork_id', $stone->id)->onlyTrashed()->count());
        $this->assertSame(3, Photograph::withTrashed()->where('artwork_id', $stone->id)->count());
    }

    public function test_pieces_touched_in_the_studio_published_or_trashed_are_left_alone(): void
    {
        $this->import(self::example('good/first'));

        $saved = $this->piece('ART-0001');
        $this->saveInStudio($saved);

        $onSite = $this->piece('ART-0002');
        $onSite->publish();

        $trashed = $this->piece('ART-0003');
        $trashed->delete();

        $versions = Artwork::withTrashed()->orderBy('id')->pluck('lock_version', 'id')->all();
        $photos = DB::table('photographs')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        [$code, $output] = $this->import(self::example('good/later'));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('ART-0001 (saved in the studio)', $output);
        $this->assertStringContainsString('ART-0002 (on the site)', $output);
        $this->assertStringContainsString('ART-0003 (in the trash)', $output);
        $this->assertStringContainsString('3 left alone', $output);

        $this->assertSame('Example stone', $this->piece('ART-0001')?->title);
        $this->assertSame($versions, Artwork::withTrashed()->whereIn('id', array_keys($versions))->orderBy('id')->pluck('lock_version', 'id')->all());
        $this->assertSame($photos, DB::table('photographs')->whereIn('id', array_column($photos, 'id'))->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());
        $this->assertTrue($this->piece('ART-0003')?->trashed());

        $record = $this->recorded(self::LATER, 'ART-0001');
        $this->assertSame('left_alone', $record['outcome']);
        $this->assertSame('saved in the studio', $record['why']);
        $this->assertNull($record['changed']);
    }

    public function test_a_piece_taken_off_the_site_again_or_given_a_photo_in_the_studio_is_left_alone(): void
    {
        $this->import(self::example('good/first'));

        $before = $this->piece('ART-0001');
        $before->publish();
        $before->unpublish();

        // An upload in the studio that was never followed by a save.
        $uploaded = $this->piece('ART-0002');
        $own = $uploaded->photographs()->sole();
        DB::table('photographs')->insert([
            ...collect((array) DB::table('photographs')->where('id', $own->id)->first())->except(['id'])->all(),
            'source_ref' => null,
            'source_path' => 'made/up.png',
            'public_token' => Photograph::newToken(),
            'position' => 1,
        ]);

        [$code, $output] = $this->import(self::example('good/later'));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('ART-0001 (was on the site before)', $output);
        $this->assertStringContainsString('ART-0002 (a photo was added in the studio)', $output);
        $this->assertSame('Example stone', $this->piece('ART-0001')?->title);
    }

    public function test_an_older_package_is_refused_after_a_newer_one_unless_asked_for(): void
    {
        $this->import(self::example('good/later'));
        $before = $this->counts();

        [$code, $output] = $this->import(self::example('good/first'));

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('before one already brought in', $output);
        $this->assertSame($before, $this->counts());

        [$code, $output] = $this->import(self::example('good/first'), ['--older' => true]);

        $this->assertSame(0, $code, $output);
        $this->assertSame('Example stone', $this->piece('ART-0001')?->title);
    }

    public function test_a_number_that_was_another_pieces_is_pointed_out(): void
    {
        $this->import(self::example('good/first'));

        $restored = $this->changed('good/later', function (array $catalog): array {
            $catalog['pieces'][3]['number'] = 'ART-0005';

            return $catalog;
        });

        [$code, $output] = $this->import($restored);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("ART-0005 was another piece's number in an earlier package", $output);
        $this->assertSame(5, Artwork::query()->count());
    }

    public function test_the_site_must_know_which_one_it_is(): void
    {
        $before = $this->counts();

        config(['site.target' => 'somewhere']);
        [$code, $output] = $this->import(self::example('good/first'));
        $this->assertSame(1, $code);
        $this->assertStringContainsString('SITE_TARGET names no site', $output);

        // A hosted site whose database is not marked, or is another site's.
        $this->becomeSite('staging', marked: false);
        [$code, $output] = $this->import(self::example('good/first'));
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not marked', $output);

        $this->becomeSite('production');
        config(['site.target' => 'staging']);
        [$code, $output] = $this->import(self::example('good/first'));
        $this->assertSame(1, $code);
        $this->assertStringContainsString('marked as "production"', $output);

        // And development with a database that is staging's.
        $this->becomeSite('staging');
        config(['site.target' => 'development']);
        [$code, $output] = $this->import(self::example('good/first'));
        $this->assertSame(1, $code);

        $this->assertSame($before, $this->counts());
    }

    public function test_a_practice_package_is_refused_on_staging(): void
    {
        $this->becomeSite('staging');
        $before = $this->counts();

        [$code, $output] = $this->import(self::example('good/first'), ['--site' => 'staging']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('practice package', $output);
        $this->assertSame($before, $this->counts());
    }

    public function test_a_hosted_site_goes_on_only_when_its_name_is_given(): void
    {
        $this->becomeSite('staging');
        $real = $this->changed('good/first', fn (array $catalog): array => [...$catalog, 'practice' => false]);
        $before = $this->counts();

        [$code, $output] = $this->import($real);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('name was not given', $output);
        $this->assertSame($before, $this->counts());

        [$code] = $this->import($real, ['--site' => 'production']);
        $this->assertSame(1, $code);
        $this->assertSame($before, $this->counts());

        // A dry run asks for no name: it writes nothing.
        [$code, $output] = $this->import($real, ['--dry-run' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertSame($before, $this->counts());

        [$code, $output] = $this->import($real, ['--site' => 'staging']);
        $this->assertSame(0, $code, $output);
        $this->assertSame(4, Artwork::query()->count());
    }

    public function test_a_photo_that_cannot_be_prepared_leaves_its_piece_incomplete_and_the_rest_go_on(): void
    {
        FailingConverter::$fails = [self::STONE_FRONT];
        $this->app->bind(PhotoConverter::class, fn () => new FailingConverter(ConversionOptions::fromConfig()));

        try {
            [$code, $output] = $this->import(self::example('good/first'));
        } finally {
            FailingConverter::$fails = [];
        }

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('ART-0001: incomplete', $output);
        $this->assertStringContainsString('IMG-0001: its sizes could not be made (unreadable)', $output);
        $this->assertStringContainsString('3 made as drafts, complete', $output);
        $this->assertStringContainsString('1 incomplete', $output);

        $record = $this->recorded(self::FIRST, 'ART-0001');
        $this->assertSame('incomplete', $record['outcome']);
        $this->assertSame('IMG-0001', $record['photos'][0]['number']);
        $this->assertSame('incomplete', $record['changed']['state']);
        $this->assertSame('complete', $this->recorded(self::FIRST, 'ART-0002')['outcome']);

        $stone = $this->piece('ART-0001');
        $this->assertSame(2, $stone?->photographs()->count());
        $this->assertSame(SizesState::Failed, $stone->photographs()->where('original_name', 'IMG-0001.jpg')->sole()->sizes_state);

        // It is not for atelier:publish.
        [, $listed] = $this->publish();
        $this->assertStringContainsString('ART-0001: its last import was incomplete (IMG-0001)', $listed);
        $this->assertSame(ListingStatus::Draft, $this->piece('ART-0001')?->status);
        $this->assertSame(ListingStatus::Published, $this->piece('ART-0002')?->status);

        // Brought in again once the fault is gone, the photo gets its sizes.
        $this->app->bind(PhotoConverter::class, fn () => new PhotoConverter(ConversionOptions::fromConfig()));
        [$code, $output] = $this->import(self::example('good/first'));

        $this->assertSame(0, $code, $output);
        $this->assertSame('complete', $this->recorded(self::FIRST, 'ART-0001')['outcome']);
        $this->assertSame(SizesState::Ready, $stone->photographs()->where('original_name', 'IMG-0001.jpg')->sole()->sizes_state);
        $this->assertSame(2, Photograph::withTrashed()->where('artwork_id', $stone->id)->count());
    }

    public function test_a_run_that_stopped_is_finished_by_the_next_without_doubles(): void
    {
        $this->import(self::example('good/first'));

        // As if it had stopped after making piece 1 and before its photos,
        // after adding piece 2's photo and before its sizes, and before
        // piece 5 at all.
        $stone = $this->piece('ART-0001');
        DB::table('photographs')->where('artwork_id', $stone?->id)->delete();

        $pair = $this->piece('ART-0002')?->photographs()->sole();
        Storage::disk('derivatives')->deleteDirectory(dirname(app(DerivativeStore::class)->path($pair, 'thumb')));
        DB::table('photographs')->where('id', $pair?->id)->update(['sizes_state' => 'pending', 'sizes' => null, 'sizes_generated_at' => null]);

        $etude = $this->piece('ART-0005');
        DB::table('photographs')->where('artwork_id', $etude?->id)->delete();
        DB::table('artwork_subject')->where('artwork_id', $etude?->id)->delete();
        DB::table('activity_log')->where('subject_id', $etude?->id)->delete();
        DB::table('artworks')->where('id', $etude?->id)->delete();

        [$code, $output] = $this->import(self::example('good/first'));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('1 made as drafts, complete', $output);
        $this->assertStringContainsString('3 untouched drafts made to match, complete', $output);
        $this->assertSame(4, Artwork::query()->count());
        $this->assertSame(5, Photograph::withTrashed()->count());
        $this->assertSame(['IMG-0001.jpg', 'IMG-0002.jpg'], $stone->photographs()->pluck('original_name')->all());
        $this->assertTrue($pair->refresh()->hasSizes());
        $this->assertTrue(app(DerivativeStore::class)->complete($pair));

        foreach (['ART-0001', 'ART-0002', 'ART-0003', 'ART-0005'] as $number) {
            $this->assertSame('complete', $this->recorded(self::FIRST, $number)['outcome']);
        }
    }

    public function test_a_save_in_the_studio_in_the_middle_stops_the_work_on_that_piece(): void
    {
        $saved = false;

        // The moment the stone's first photo is added, its piece is saved in the studio.
        Photograph::created(function (Photograph $photo) use (&$saved): void {
            if (! $saved && $photo->original_name === 'IMG-0001.jpg') {
                $saved = true;
                Artwork::query()->whereKey($photo->artwork_id)->update(['last_save_id' => (string) str()->uuid(), 'title' => 'Hers now']);
            }
        });

        [$code, $output] = $this->import(self::example('good/first'));

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('ART-0001: incomplete, saved in the studio while it was being brought in', $output);

        $stone = $this->piece('ART-0001');
        $this->assertSame('Hers now', $stone?->title);
        $this->assertSame(['IMG-0001.jpg'], $stone->photographs()->pluck('original_name')->all());
        $this->assertSame('incomplete', $this->recorded(self::FIRST, 'ART-0001')['outcome']);
        $this->assertSame('IMG-0002', $this->recorded(self::FIRST, 'ART-0001')['photos'][0]['number']);
        $this->assertSame(3, Artwork::query()->whereNull('last_save_id')->count());

        // And the next run leaves it alone, keeping the record of what it had made.
        [$code, $output] = $this->import(self::example('good/first'));
        $this->assertSame(0, $code, $output);
        $this->assertSame('Hers now', $this->piece('ART-0001')?->title);
        $this->assertSame('left_alone', $this->recorded(self::FIRST, 'ART-0001')['outcome']);
        $this->assertSame('incomplete', $this->recorded(self::FIRST, 'ART-0001')['changed']['state']);
    }

    public function test_every_change_moves_the_version_on_and_never_marks_a_save(): void
    {
        $this->import(self::example('good/first'));
        $stone = $this->piece('ART-0001');
        $made = $stone?->lock_version;

        // Two photos were added after the piece was made.
        $this->assertGreaterThanOrEqual(2, $made);

        // A package that changes only a photo's words and the order.
        $reordered = $this->changed('good/first', function (array $catalog): array {
            $catalog['made_at'] = '2026-01-01T11:00:00Z';
            $catalog['pieces'][0]['photos'] = array_reverse($catalog['pieces'][0]['photos']);
            $catalog['pieces'][0]['photos'][0]['caption'] = 'A new caption';

            return $catalog;
        });

        $this->assertSame(0, $this->import($reordered)[0]);

        $stone = $this->piece('ART-0001');
        $this->assertSame($made + 1, $stone?->lock_version);
        $this->assertNull($stone->last_save_id);
        $this->assertSame(['IMG-0002.jpg', 'IMG-0001.jpg'], $stone->photographs()->pluck('original_name')->all());
        $this->assertSame('A new caption', $stone->photographs()->first()?->caption);
    }

    public function test_another_file_under_a_photos_id_is_left_and_its_piece_listed(): void
    {
        $this->import(self::example('good/first'));
        $photo = $this->piece('ART-0002')?->photographs()->sole();
        DB::table('photographs')->where('id', $photo?->id)->update(['checksum_sha256' => str_repeat('a', 64)]);

        [$code, $output] = $this->import(self::example('good/first'));

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('IMG-0003: the site has another file under this photo\'s ID', $output);
        $this->assertSame(1, Photograph::withTrashed()->where('artwork_id', $photo?->artwork_id)->count());
        $this->assertSame('incomplete', $this->recorded(self::FIRST, 'ART-0002')['outcome']);
    }

    public function test_an_existing_pieces_selling_details_are_never_changed(): void
    {
        $this->import(self::example('good/first'));
        $stone = $this->piece('ART-0001');
        DB::table('artworks')->where('id', $stone?->id)->update([
            'price_cents' => 12300, 'availability' => 'available', 'sales_method' => 'fixed_price', 'is_featured' => true, 'private_note' => 'Hers',
        ]);
        DB::table('photographs')->where('artwork_id', $stone?->id)->update(['label' => 'Reverse']);

        $this->assertSame(0, $this->import(self::example('good/later'))[0]);

        $stone = $this->piece('ART-0001')?->makeVisible('private_note');
        $this->assertSame('Example stone, renamed', $stone?->title);
        $this->assertSame(12300, $stone->price_cents);
        $this->assertSame(Availability::Available, $stone->availability);
        $this->assertSame(SalesMethod::FixedPrice, $stone->sales_method);
        $this->assertTrue($stone->is_featured);
        $this->assertSame('Hers', $stone->private_note);
        $this->assertSame('Reverse', $stone->photographs()->where('original_name', 'IMG-0002.jpg')->sole()->label);
    }
}
