<?php

namespace Tests\Feature\Site;

use App\Demo\ArchiveDemo;
use App\Demo\SampleArtwork;
use App\Demo\SamplePainter;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use Database\Seeders\CategorySeeder;
use Database\Seeders\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\Catalog\SyntheticArchive;
use Tests\TestCase;

/**
 * `php artisan demo:catalog` (D-138; Phase 4 plan, section 11), over a tiny
 * made-up archive: ledgers written by the test and pictures painted in
 * code. No real artwork, title or ledger row is ever in the repository.
 * Every photograph is really checked, stored and converted.
 */
class DemoCatalogTest extends TestCase
{
    use RefreshDatabase;

    private SyntheticArchive $archive;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['originals', 'derivatives', 'public', 'temp'] as $disk) {
            Storage::fake((string) config("photos.disks.{$disk}"));
        }

        $this->seed([CategorySeeder::class, SubjectSeeder::class]);
        $this->archive = new SyntheticArchive(app(SamplePainter::class));
        $this->beforeApplicationDestroyed(fn () => $this->archive->cleanUp());
    }

    /**
     * Four pieces that can be shown, one for each thing the command must
     * tell apart, and four that cannot or need care.
     */
    private function fill(): void
    {
        $this->archive
            // A stone with a reverse, an archived duplicate and a layered file.
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', 'IMG-0001', [
                'support' => 'stone', 'subject_tags' => 'lake; made-up word', 'notes' => 'A made-up cataloguer\'s note.',
            ])
            ->photo('IMG-0001', 'ART-0001', 'front', 600, 450)
            ->photo('IMG-0002', 'ART-0001', 'back', 560, 420)
            ->photo('IMG-0003', 'ART-0001', 'front', 300, 200, 'Archive/Duplicates')
            ->photo('IMG-0004', 'ART-0001', 'layers', 300, 200, 'Needs-Refinement', 'psd', ['extension' => '.psd'])
            // A stone with a production-ready photograph, a doubtful support and a file that has changed.
            ->piece('ART-0002', 'Made-up Cat', 'Animal Rock', 'IMG-0005', [
                'title_status' => 'confirmed', 'support' => 'glass bottle (label; unverified)', 'subject_tags' => 'cat;peekaboo',
            ])
            ->photo('IMG-0005', 'ART-0002', 'front', 500, 500, 'Production-Ready')
            ->photo('IMG-0006', 'ART-0002', 'front', 480, 480)
            ->photo('IMG-0007', 'ART-0002', 'side', 400, 300, 'Needs-Refinement', 'jpeg', ['sha256' => str_repeat('0', 64)])
            // A wide painting whose medium is only believed.
            ->piece('ART-0003', 'Made-up Panorama', 'Framed Artwork', 'IMG-0008', ['medium' => 'pastel (owner believes)'])
            ->photo('IMG-0008', 'ART-0003', 'framed', 900, 300, 'Needs-Refinement', 'png')
            // A painted object.
            ->piece('ART-0004', 'Made-up Teapot', 'Scenic Object', 'IMG-0009', ['support' => 'driftwood'])
            ->photo('IMG-0009', 'ART-0004', 'three-quarter', 420, 520)
            // Merged into another; a category the map does not know; shown only in a group; its only file gone.
            ->piece('ART-0005', 'Made-up Pond Study', 'Scenic Rock', '', ['identity_status' => 'merged into ART-0001'])
            ->piece('ART-0006', 'Made-up Sculpture', 'Sculpture', 'IMG-0010')
            ->photo('IMG-0010', 'ART-0006', 'front', 300, 300)
            ->piece('ART-0007', 'Made-up Pebble', 'Miniature Painted Stone', 'IMG-0011')
            ->photo('IMG-0011', ['ART-0007', 'ART-0001'], 'group', 640, 360)
            ->piece('ART-0008', 'Made-up Ghost', 'Scenic Rock', 'IMG-0012')
            ->photo('IMG-0012', 'ART-0008', 'front', 300, 300, 'Needs-Refinement', 'jpeg', ['file' => 'none'])
            ->write();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function run_(array $options = [], ?string $archive = null): string
    {
        $output = new BufferedOutput;
        $status = Artisan::call('demo:catalog', ['--archive' => $archive ?? $this->archive->root, ...$options], $output);
        $text = $output->fetch();

        $this->assertSame(0, $status, $text);

        return $text;
    }

    private function piece(string $id): Artwork
    {
        return Artwork::withTrashed()->where('source_ref', ArchiveDemo::reference($id))->firstOrFail();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherEnvironments(): array
    {
        return [
            'production' => ['production'],
            'staging' => ['staging'],
            'the browser-testing instance' => ['e2e'],
            'capitalised' => ['Local'],
            'misspelt' => ['locale'],
            'empty' => [''],
        ];
    }

    #[DataProvider('otherEnvironments')]
    public function test_it_refuses_to_run_anywhere_but_the_developers_own_copy(string $environment): void
    {
        $this->fill();
        $this->app->detectEnvironment(fn () => $environment);

        foreach ([[], ['--dry-run' => true], ['--remove' => true], ['--restore' => true]] as $options) {
            $this->artisan('demo:catalog', ['--archive' => $this->archive->root, ...$options])
                ->expectsOutputToContain("runs only on the developer's own copy")
                ->assertFailed();
        }

        $this->assertSame(0, Artwork::withTrashed()->count());
    }

    public function test_it_runs_on_a_local_copy(): void
    {
        $this->app->detectEnvironment(fn () => 'local');

        $this->artisan('demo:catalog', ['--remove' => true])
            ->expectsOutputToContain('Moved 0 archive pieces to the trash')
            ->assertSuccessful();
    }

    public function test_a_missing_archive_and_bad_options_are_said_plainly(): void
    {
        $this->artisan('demo:catalog', ['--archive' => $this->archive->root.'/nowhere'])
            ->expectsOutputToContain('The archive folder was not found')
            ->assertFailed();
        $this->artisan('demo:catalog', ['--archive' => $this->archive->root])
            ->expectsOutputToContain('art-catalog.csv')
            ->assertFailed();
        $this->artisan('demo:catalog', ['--limit' => 0])->assertExitCode(2);
        $this->artisan('demo:catalog', ['--photos' => 'many'])->assertExitCode(2);

        $this->assertSame(0, Artwork::withTrashed()->count());
    }

    public function test_a_dry_run_reports_and_writes_nothing(): void
    {
        $this->fill();
        $before = $this->archive->fingerprint();

        $output = $this->run_(['--all' => true, '--dry-run' => true]);

        $this->assertStringContainsString('Dry run: nothing was written.', $output);
        $this->assertStringContainsString('6  would be created', $output);
        $this->assertStringContainsString('5  would go on the site', $output);
        $this->assertStringContainsString('6  would be imported', $output);
        $this->assertStringContainsString('1  checksum differs from the ledger', $output);
        $this->assertStringContainsString('1  file not found in the archive', $output);
        $this->assertStringContainsString('Categories with no collection: 1', $output);

        $this->assertSame(0, Artwork::withTrashed()->count());
        $this->assertSame(0, Photograph::withTrashed()->count());
        $this->assertSame([], Storage::disk((string) config('photos.disks.originals'))->allFiles());
        $this->assertSame([], Storage::disk((string) config('photos.disks.derivatives'))->allFiles());
        $this->assertSame($before, $this->archive->fingerprint(), 'The archive is untouched.');
    }

    public function test_pieces_come_through_the_real_photo_code_with_ledger_facts_and_inferences_kept_apart(): void
    {
        $this->fill();
        $before = $this->archive->fingerprint();

        $output = $this->run_(['--all' => true]);

        $this->assertSame($before, $this->archive->fingerprint(), 'The archive is untouched.');
        $this->assertSame(6, ArchiveDemo::query()->count());
        $this->assertStringContainsString('6  created', $output);
        $this->assertStringContainsString('5  on the site', $output);
        $this->assertStringContainsString('6  imported', $output);

        // Counts only: no title, tag or file name unless asked for with -v.
        $this->assertStringNotContainsString('Made-up', $output);
        $this->assertStringNotContainsString('made-up word', $output);
        $this->assertStringNotContainsString('.jpg', $output);
        $this->assertStringContainsString('Tags with no subject: 1', $output);

        // The stone: what the ledger states.
        $pond = $this->piece('ART-0001');
        $this->assertSame('archive-demo:ART-0001', $pond->source_ref);
        $this->assertSame('Made-up Pond', $pond->title);
        $this->assertSame('Stone', $pond->support);
        $this->assertNull($pond->medium);

        // Nothing invented.
        $this->assertNull($pond->year);
        $this->assertNull($pond->dimensions);
        $this->assertNull($pond->price_cents);
        $this->assertNull($pond->summary);
        $this->assertNull($pond->description);

        // Inferred for demonstration.
        $this->assertSame('stones', $pond->category?->slug);
        $this->assertSame(['landscapes'], $pond->subjects->pluck('slug')->all());
        $this->assertSame(Availability::NotForSale, $pond->availability);
        $this->assertSame(ListingStatus::Published, $pond->status);
        $this->assertSame('made-up-pond', $pond->slug);

        // The private note says which is which.
        $note = (string) $pond->private_note;
        $this->assertStringContainsString('Identifier: ART-0001', $note);
        $this->assertStringContainsString('status "proposed", not confirmed by the artist', $note);
        $this->assertStringContainsString('Category: Scenic Rock', $note);
        $this->assertStringContainsString('INFERRED FOR DEMONSTRATION, NOT CONFIRMED', $note);
        $this->assertStringContainsString('Collection: Stones (from the category)', $note);
        $this->assertStringContainsString('no subject for: made-up word', $note);
        $this->assertStringContainsString('none invented', $note);
        $this->assertStringContainsString('A made-up cataloguer\'s note.', $note);
        $this->assertLessThan(strpos($note, 'INFERRED FOR DEMONSTRATION'), strpos($note, 'Category: Scenic Rock'));
        $this->assertLessThanOrEqual(2000, mb_strlen($note));

        // Its photographs: the preferred one first, "back" as Reverse; never the archived copy, the layered file or the group.
        $photos = Photograph::query()->where('artwork_id', $pond->id)->inOrder()->get();
        $this->assertSame(['archive-demo:ART-0001/IMG-0001', 'archive-demo:ART-0001/IMG-0002'], $photos->pluck('source_ref')->all());
        $this->assertSame(['Front', 'Reverse'], $photos->pluck('label')->all());
        // Described from the title alone: the labels, her working words, stay in the studio (D-241).
        $this->assertSame(['Photograph of Made-up Pond', 'Photograph of Made-up Pond'], $photos->pluck('alt_text')->all());
        $this->assertNull($photos->pluck('caption')->filter()->first(), 'No label is made a caption.');

        $publisher = app(PhotoPublisher::class);
        $originals = Storage::disk((string) config('photos.disks.originals'));

        foreach ($photos as $photo) {
            $this->assertSame(SizesState::Ready, $photo->sizes_state);
            $this->assertSame($photo->checksum_sha256, hash('sha256', (string) $originals->get($photo->source_path)), 'The source is kept byte for byte.');
            $this->assertTrue($publisher->disk()->exists($publisher->publicPath($photo->public_token, 'full')), 'The public copy is there.');
            $this->assertNull($photo->uploaded_by);
        }

        $this->assertSame([600, 450], [$photos[0]->width, $photos[0]->height]);
        $this->assertSame(hash_file('sha256', $this->archive->root.'/Needs-Refinement/img-0001__front.jpg'), $photos[0]->checksum_sha256);

        // The cat: confirmed title, doubtful support kept out of the public field, changed file skipped,
        // the production-ready front used and the other front passed over.
        $cat = $this->piece('ART-0002');
        $this->assertNull($cat->support);
        $this->assertStringContainsString('status "confirmed"', (string) $cat->private_note);
        $this->assertStringNotContainsString('not confirmed by the artist', (string) $cat->private_note);
        $this->assertStringContainsString('Support: glass bottle (label; unverified) (doubtful, so not shown)', (string) $cat->private_note);
        $this->assertEqualsCanonicalizing(['animals-and-pets', 'whimsy'], $cat->subjects->pluck('slug')->all());
        $this->assertSame(['archive-demo:ART-0002/IMG-0005'], Photograph::query()->where('artwork_id', $cat->id)->pluck('source_ref')->all());
        $this->assertStringContainsString('1  checksum differs from the ledger', $output);

        // The painting: a believed medium is not shown; a PNG keeps its kind.
        $panorama = $this->piece('ART-0003');
        $this->assertNull($panorama->medium);
        $this->assertSame('paintings-and-drawings', $panorama->category?->slug);
        $this->assertSame('image/png', Photograph::query()->where('artwork_id', $panorama->id)->value('mime_type'));
        $this->assertSame('painted-objects', $this->piece('ART-0004')->category?->slug);
        $this->assertSame('Driftwood', $this->piece('ART-0004')->support);

        // With --all, the piece shown only in a group has that photograph, under its own reference.
        $pebble = $this->piece('ART-0007');
        $this->assertSame(['archive-demo:ART-0007/IMG-0011'], Photograph::query()->where('artwork_id', $pebble->id)->pluck('source_ref')->all());

        // Its only file is gone: made, left as a draft, and off the site.
        $ghost = $this->piece('ART-0008');
        $this->assertSame(ListingStatus::Draft, $ghost->status);
        $this->assertSame(0, Photograph::withTrashed()->where('artwork_id', $ghost->id)->count());
        $this->assertStringContainsString('1  no photograph could be used', $output);

        // Left out altogether: the merged row and the unknown category.
        $this->assertSame(0, Artwork::withTrashed()->whereIn('source_ref', ['archive-demo:ART-0005', 'archive-demo:ART-0006'])->count());

        // One featured piece for each collection, and the site shows them.
        $this->assertSame(3, ArchiveDemo::query()->where('is_featured', true)->count());
        $this->get('/artwork/made-up-pond')->assertOk();
        $this->get('/gallery')->assertInertia(fn ($page) => $page->where('pagination.total', 5));
    }

    public function test_a_second_run_adds_nothing_and_leaves_everything_as_it_is(): void
    {
        $this->fill();
        $this->run_(['--all' => true]);

        // In the studio since: a title changed, a photograph removed, a piece hidden.
        $pond = $this->piece('ART-0001');
        $pond->forceFill(['title' => 'Her Own Title', 'private_note' => 'Her note.', 'last_save_id' => (string) Str::uuid()])->save();
        Photograph::query()->where('source_ref', 'archive-demo:ART-0001/IMG-0002')->firstOrFail()->delete();
        // A photograph imported before descriptions stopped naming the label
        // keeps its description word for word: a later run rewrites nothing.
        $earlier = Photograph::query()->where('source_ref', 'archive-demo:ART-0001/IMG-0001')->firstOrFail();
        $earlier->forceFill(['alt_text' => 'Photograph of Made-up Pond (front)'])->save();
        $this->piece('ART-0004')->archive();
        $hers = Artwork::factory()->published()->create(['category_id' => Category::query()->value('id')]);

        $snapshot = fn () => [
            Artwork::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            Photograph::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            count(Storage::disk((string) config('photos.disks.originals'))->allFiles()),
        ];
        $before = $snapshot();

        $output = $this->run_(['--all' => true]);

        $this->assertSame($before, $snapshot(), 'No row and no source file was added or changed.');
        $this->assertStringContainsString('Nothing new', $output);
        $this->assertStringNotContainsString('created', $output);
        $this->assertStringNotContainsString('imported', $output);
        $this->assertSame('Her Own Title', $pond->refresh()->title);
        $this->assertSame('Photograph of Made-up Pond (front)', $earlier->refresh()->alt_text);
        $this->assertSame(ListingStatus::Archived, $this->piece('ART-0004')->status);
        $this->assertFalse($hers->refresh()->trashed());
    }

    public function test_a_later_run_adds_only_what_is_missing(): void
    {
        $this->fill();

        $this->run_(['--limit' => 2]);
        $first = ArchiveDemo::query()->pluck('id', 'source_ref')->all();
        $this->assertCount(2, $first);

        $output = $this->run_(['--all' => true]);

        $this->assertStringContainsString('4  created', $output);
        $this->assertStringContainsString('2  existing', $output);
        $this->assertSame(6, ArchiveDemo::query()->count());

        foreach ($first as $reference => $id) {
            $this->assertSame($id, Artwork::query()->where('source_ref', $reference)->value('id'), 'The same row, not a second copy.');
        }
    }

    public function test_a_piece_a_stopped_run_left_half_made_is_finished(): void
    {
        $this->fill();

        // As a run stopped after making the piece and before its photographs.
        $half = new Artwork;
        $half->fill(['category_id' => Category::query()->where('slug', 'stones')->value('id'), 'title' => 'Made-up Pond']);
        $half->forceFill(['source_ref' => 'archive-demo:ART-0001'])->save();

        $output = $this->run_(['--all' => true]);

        $this->assertStringContainsString('1  completed', $output);
        $this->assertSame($half->id, $this->piece('ART-0001')->id);
        $this->assertSame(ListingStatus::Published, $half->refresh()->status);
        $this->assertSame(2, Photograph::query()->where('artwork_id', $half->id)->count());
    }

    public function test_the_upload_limits_apply_and_a_refused_file_is_reported_not_fatal(): void
    {
        $this->archive
            ->piece('ART-0101', 'Made-up Long One', 'Scenic Rock', 'IMG-0101')
            ->photo('IMG-0101', 'ART-0101', 'front', 800, 200)
            ->photo('IMG-0102', 'ART-0101', 'side', 400, 200)
            ->piece('ART-0102', 'Made-up Large One', 'Scenic Rock', 'IMG-0103')
            ->photo('IMG-0103', 'ART-0102', 'front', 500, 500)
            ->write();

        // The longest side, and the number of pixels.
        config(['photos.upload.max_side' => 600, 'photos.upload.max_pixels' => 200_000]);

        $output = $this->run_(['--all' => true, '-v' => true]);

        $this->assertStringContainsString('1  longer than the upload limit', $output);
        $this->assertStringContainsString('1  more pixels than the upload limit', $output);
        $this->assertStringContainsString('ART-0101 IMG-0101: skipped, longer than the upload limit', $output);
        $this->assertSame(['archive-demo:ART-0101/IMG-0102'], Photograph::query()->where('artwork_id', $this->piece('ART-0101')->id)->pluck('source_ref')->all());
        $this->assertSame(ListingStatus::Published, $this->piece('ART-0101')->status, 'On the site with the photograph that passed.');
        $this->assertSame(ListingStatus::Draft, $this->piece('ART-0102')->status, 'No photograph passed: a draft.');

        // The size of the file: a piece added to the ledger since, and the draft above, tried again.
        config(['photos.upload.max_bytes' => 100]);
        $this->archive->piece('ART-0103', 'Made-up Third', 'Scenic Rock', 'IMG-0104')->photo('IMG-0104', 'ART-0103', 'front', 300, 300)->write();

        $this->assertStringContainsString('2  larger than the upload limit', $this->run_(['--all' => true]));
        $this->assertSame(ListingStatus::Draft, $this->piece('ART-0103')->status);
        $this->assertCount(1, Storage::disk((string) config('photos.disks.originals'))->allFiles(), 'Only the one accepted file was stored.');
    }

    public function test_removal_trashes_only_what_this_command_made_and_restore_brings_it_back(): void
    {
        $this->fill();

        // Hers, the painted samples, and one from a later real import: none of them this command's.
        $hers = Artwork::factory()->published()->create(['category_id' => Category::query()->value('id')]);
        $imported = Artwork::factory()->published()->create(['category_id' => Category::query()->value('id')]);
        $imported->forceFill(['source_ref' => 'ART-0001'])->saveQuietly();
        $this->artisan('demo:artwork', ['--count' => 1])->assertSuccessful();

        $this->run_(['--limit' => 3]);
        $photos = Photograph::query()->whereIn('artwork_id', ArchiveDemo::query()->pluck('id'))->get();
        $originals = Storage::disk((string) config('photos.disks.originals'));
        $publisher = app(PhotoPublisher::class);
        $this->assertGreaterThanOrEqual(3, $photos->count());

        $this->artisan('demo:catalog', ['--remove' => true])
            ->expectsOutputToContain('Moved 3 archive pieces to the trash')
            ->assertSuccessful();

        $this->assertSame(0, ArchiveDemo::query()->count());
        $this->assertSame(3, ArchiveDemo::query()->onlyTrashed()->count(), 'Trashed, not deleted.');
        $this->assertFalse($hers->refresh()->trashed());
        $this->assertFalse($imported->refresh()->trashed());
        $this->assertSame(1, SampleArtwork::query()->count(), 'The painted samples are not this command\'s.');
        $this->assertSame($photos->count(), Photograph::withTrashed()->whereIn('id', $photos->modelKeys())->count(), 'No photograph row is deleted.');

        foreach ($photos as $photo) {
            $this->assertTrue($originals->exists($photo->source_path), 'No source file is deleted.');
            $this->assertFalse($publisher->disk()->exists($publisher->publicPath($photo->public_token, 'full')), 'The public copies are withdrawn.');
        }

        // And the samples' own removal does not take these.
        $this->artisan('demo:catalog', ['--restore' => true])
            ->expectsOutputToContain('Brought 3 archive pieces back from the trash')
            ->assertSuccessful();
        $this->artisan('demo:artwork', ['--remove' => true])->assertSuccessful();
        $this->assertSame(3, ArchiveDemo::query()->count());

        // A piece in the trash is left there by a later run.
        $this->artisan('demo:catalog', ['--remove' => true])->assertSuccessful();
        $output = $this->run_(['--limit' => 3]);
        $this->assertStringContainsString('3  in the trash, left there', $output);
        $this->assertSame(0, ArchiveDemo::query()->count());
    }
}
