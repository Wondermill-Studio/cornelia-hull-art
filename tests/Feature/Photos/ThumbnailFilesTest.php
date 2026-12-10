<?php

namespace Tests\Feature\Photos;

use App\Actions\Photos\RemovePhoto;
use App\Actions\Photos\RestorePhoto;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Jobs\GenerateThumbnail;
use App\Models\Artwork;
use App\Models\ArtworkThumbnail;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\ImageLibrary;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\PhotoPublisher;
use App\Photos\Thumbnails\ThumbnailCrop;
use App\Photos\ThumbnailSizes;
use App\Photos\Upload\FileSniffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Imagick;
use Tests\Support\Photos\AuthorsThumbnails;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The files of an authored thumbnail (docs/plans/thumbnail-authoring.md,
 * section 3): cut exactly, never enlarged, the right way up and without
 * metadata; never a hand on the source; public only while the piece and
 * the source are; a new address with every render; and safe from the three
 * sweepers (PhotoPublisher's publish and reconcile, photos:clean-temp).
 * Every disk here is a fake of the test run (WorksWithPhotos).
 */
class ThumbnailFilesTest extends TestCase
{
    use AuthorsThumbnails;
    use RefreshDatabase;
    use WorksWithPhotos;

    private const WIDTHS = ['small' => 320, 'medium' => 640, 'large' => 960];

    private User $editor;

    private Artwork $piece;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
        $this->piece = Artwork::factory()->create();
        $this->out = sys_get_temp_dir().'/thumbnail-test-'.bin2hex(random_bytes(6));
        mkdir($this->out, 0700, true);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->out.'/*') ?: []);
        @rmdir($this->out);

        parent::tearDown();
    }

    // The crop itself -------------------------------------------------------

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $crop
     * @return array<string, Imagick>
     */
    private function cut(string $source, array $crop, string $kind = FileSniffer::JPEG): array
    {
        $result = (new PhotoConverter(ConversionOptions::fromConfig()))
            ->convertCrop($source, $kind, $this->out, new ThumbnailCrop(...$crop), self::WIDTHS);
        $images = [];

        foreach (array_keys(self::WIDTHS) as $name) {
            $image = ImageLibrary::open();
            $image->readImage("{$this->out}/{$name}.webp");
            $this->assertSame('WEBP', $image->getImageFormat());
            $this->assertSame([$image->getImageWidth(), $image->getImageHeight()], [$result->sizes[$name]['width'], $result->sizes[$name]['height']]);
            $images[$name] = $image;
        }

        return $images;
    }

    /** red, green or white: the sample's corner blocks and its ground. */
    private function colourAt(Imagick $image, int $x, int $y): string
    {
        $c = $image->getImagePixelColor($x, $y)->getColor();

        return match (true) {
            $c['r'] > 200 && $c['g'] < 60 && $c['b'] < 60 => 'red',
            $c['g'] > 120 && $c['r'] < 60 && $c['b'] < 60 => 'green',
            $c['r'] > 230 && $c['g'] > 230 && $c['b'] > 230 => 'white',
            default => "rgb({$c['r']},{$c['g']},{$c['b']})",
        };
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function sizeOf(Imagick $image): array
    {
        return [$image->getImageWidth(), $image->getImageHeight()];
    }

    public function test_the_crop_is_cut_to_the_pixel_and_made_at_each_width_never_enlarged(): void
    {
        // 2400 x 1600 with a 400 pixel red block top left, green bottom right.
        $source = $this->samples->jpeg(2400, 1600);

        // The left 1200 x 1200: wider than every width, so each is made.
        $images = $this->cut($source, [0.0, 0.0, 0.5, 0.75]);
        $this->assertSame([[320, 320], [640, 640], [960, 960]], array_values(array_map($this->sizeOf(...), $images)));
        // The red block is the top-left third of the crop, and nothing else.
        $this->assertSame('red', $this->colourAt($images['large'], 4, 4));
        $this->assertSame('red', $this->colourAt($images['large'], 314, 314));
        $this->assertSame('white', $this->colourAt($images['large'], 326, 326));
        $this->assertSame('white', $this->colourAt($images['large'], 955, 955));

        // A 600 x 400 crop: the small width is made; the others keep the
        // crop's own size.
        $images = $this->cut($source, [0.75, 0.75, 0.25, 0.25]);
        $this->assertSame([[320, 213], [600, 400], [600, 400]], array_values(array_map($this->sizeOf(...), $images)));
        // Its right two thirds are the green block: from x = 200 of 600.
        $this->assertSame('white', $this->colourAt($images['large'], 194, 395));
        $this->assertSame('green', $this->colourAt($images['large'], 206, 5));
        $this->assertSame('green', $this->colourAt($images['large'], 595, 395));

        // PNG and WebP sources are cut the same way.
        $this->assertSame([300, 200], $this->sizeOf($this->cut($this->samples->png(600, 400), [0.5, 0.5, 0.5, 0.5], FileSniffer::PNG)['large']));
        $this->assertSame([300, 200], $this->sizeOf($this->cut($this->samples->webp(600, 400), [0.5, 0.5, 0.5, 0.5], FileSniffer::WEBP)['large']));
    }

    public function test_the_crop_is_of_the_photograph_the_right_way_up(): void
    {
        // Stored on its side with flag 6; upright it is 600 x 400, red top left.
        $images = $this->cut($this->samples->jpegWithMetadata(600, 400, 6), [0.0, 0.0, 0.5, 0.5]);
        $this->assertSame([300, 200], $this->sizeOf($images['large']));
        $this->assertSame('red', $this->colourAt($images['large'], 4, 4));
        $this->assertContains($images['large']->getImageOrientation(), [Imagick::ORIENTATION_UNDEFINED, Imagick::ORIENTATION_TOPLEFT]);

        // Flag 3 (upside down): the stored bottom-right green block is top left.
        $images = $this->cut($this->samples->jpegWithOrientation(3, 600, 400), [0.0, 0.0, 0.5, 0.5]);
        $this->assertSame([300, 200], $this->sizeOf($images['large']));
        $this->assertSame('green', $this->colourAt($images['large'], 4, 4));

        // Flag 8 (turn 270 degrees): it is 400 x 600, the stored top-left
        // red block now bottom left.
        $images = $this->cut($this->samples->jpegWithOrientation(8, 600, 400), [0.0, 0.5, 0.5, 0.5]);
        $this->assertSame([200, 300], $this->sizeOf($images['large']));
        $this->assertSame('red', $this->colourAt($images['large'], 4, 295));

        // An invalid flag counts as normal.
        $images = $this->cut($this->samples->jpegWithOrientation(9, 600, 400), [0.0, 0.0, 0.5, 0.5]);
        $this->assertSame('red', $this->colourAt($images['large'], 4, 4));
    }

    public function test_location_camera_and_author_are_not_carried_into_a_thumbnail(): void
    {
        $source = $this->samples->jpegWithMetadata();
        $this->assertStringContainsString('SERIAL-0042-SYN', (string) file_get_contents($source));

        $images = $this->cut($source, [0.1, 0.1, 0.8, 0.8]);

        foreach (array_keys(self::WIDTHS) as $name) {
            $bytes = (string) file_get_contents("{$this->out}/{$name}.webp");

            foreach (['Synthetic', 'SYN-1', 'SERIAL-0042', 'Exif', 'EXIF', 'XMP ', 'ICCP', 'http://ns.adobe.com'] as $needle) {
                $this->assertStringNotContainsString($needle, $bytes, "{$name} still holds {$needle}.");
            }

            $this->assertSame([], $images[$name]->getImageProfiles('*', false));
        }
    }

    public function test_a_wide_gamut_source_is_converted_to_srgb_before_it_is_cut(): void
    {
        $image = $this->cut($this->samples->displayP3Patch(), [0.25, 0.25, 0.5, 0.5])['large'];
        $c = $image->getImagePixelColor(10, 10)->getColor();

        // As PhotoConverterTest finds of the whole photograph: redder than the stored numbers.
        $this->assertGreaterThan(205, $c['r']);
        $this->assertSame([], $image->getImageProfiles('icc', false));
    }

    // The pipeline -----------------------------------------------------------

    private function render(ArtworkThumbnail $thumbnail): ArtworkThumbnail
    {
        app(ThumbnailSizes::class)->generate($thumbnail);

        return $thumbnail->refresh();
    }

    /**
     * @return list<string>
     */
    private function publicFilesOfThumbnail(ArtworkThumbnail $thumbnail): array
    {
        return array_values($this->publicDisk()->allFiles(PhotoPublisher::directory().'/'.$thumbnail->refresh()->public_token));
    }

    /**
     * @return list<string>
     */
    private function privateFiles(): array
    {
        return array_values($this->derivativesDisk()->allFiles('thumbnails'));
    }

    public function test_rendering_replacing_and_removing_a_thumbnail_never_touches_a_source(): void
    {
        $first = $this->upload($this->editor, $this->piece, $this->samples->jpeg(1200, 800));
        $second = $this->upload($this->editor, $this->piece, $this->samples->png(900, 900));
        $this->piece->publish();
        $sources = fn (): array => collect($this->originals()->allFiles())
            ->mapWithKeys(fn (string $path) => [$path => hash('sha256', (string) $this->originals()->get($path)).'@'.$this->originals()->lastModified($path)])
            ->all();
        $before = $sources();
        $this->assertCount(2, $before);

        $thumbnail = $this->render($this->thumbnailOf($this->piece, $first));
        $this->assertSame(SizesState::Ready, $thumbnail->render_state);
        $this->assertTrue($thumbnail->isCurrent());
        $this->assertSame(['width' => 600, 'height' => 400], $thumbnail->renderedSizes()['large']);
        $this->assertCount(3, $this->privateFiles());
        $this->assertCount(3, $this->publicFilesOfThumbnail($thumbnail));

        // A new crop, another source, the files made again, and removal.
        $this->render($this->thumbnailOf($this->piece, $first, ['x' => 0.0, 'y' => 0.0, 'width' => 0.3, 'height' => 0.3]));
        $thumbnail = $this->render($this->thumbnailOf($this->piece, $second));
        $this->assertSame($second->id, $thumbnail->renderedPhotographId());
        $this->artisan('photos:regenerate', ['--all' => true, '--now' => true])->assertSuccessful();
        $token = $thumbnail->refresh()->public_token;
        $thumbnail->delete();
        app(PhotoPublisher::class)->forgetThumbnail($this->piece->id, $token);

        $this->assertSame([], $this->privateFiles());
        $this->assertFalse($this->publicDisk()->exists("photos/{$token}"));
        $this->assertSame($before, $sources(), 'a source was written, moved or deleted');
        $this->assertSame($first->checksum_sha256, $this->sourceChecksum($first));
        $this->assertSame($second->checksum_sha256, $this->sourceChecksum($second));
        // And the photographs' own public copies are where they were.
        $this->assertCount(3, $this->publicFilesOf($first));
        $this->assertCount(3, $this->publicFilesOf($second));
    }

    public function test_a_new_render_is_published_at_a_new_address_and_the_earlier_folder_is_gone(): void
    {
        $photo = $this->upload($this->editor, $this->piece, $this->samples->jpeg(1200, 800));
        $this->piece->publish();
        $thumbnail = $this->render($this->thumbnailOf($this->piece, $photo));
        $earlier = $thumbnail->public_token;
        $earlierBytes = $this->publicDisk()->get("photos/{$earlier}/large.webp");

        // The definition moves on: the earlier files still serve.
        $thumbnail = $this->thumbnailOf($this->piece, $photo, ['x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 1.0]);
        $this->assertFalse($thumbnail->isCurrent());
        app(PhotoPublisher::class)->syncThumbnail($this->piece->id);
        $this->assertSame($earlier, $thumbnail->refresh()->public_token);
        $this->assertSame($earlierBytes, $this->publicDisk()->get("photos/{$earlier}/large.webp"));

        $thumbnail = $this->render($thumbnail);

        $this->assertNotSame($earlier, $thumbnail->public_token);
        $this->assertFalse($this->publicDisk()->exists("photos/{$earlier}"));
        $this->assertCount(3, $this->publicFilesOfThumbnail($thumbnail));
        $this->assertNotSame($earlierBytes, $this->publicDisk()->get("photos/{$thumbnail->public_token}/large.webp"));
        $this->assertSame(['width' => 960, 'height' => 640], $thumbnail->renderedSizes()['large']);
        // A mask or hiding the source makes no new file and no new address.
        $this->thumbnailOf($this->piece, $photo, ['x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 1.0], ['mask' => ['type' => 'ellipse'], 'hides_source' => true]);
        $this->assertTrue($thumbnail->refresh()->isCurrent());
    }

    public function test_a_thumbnail_is_public_only_while_its_piece_and_its_source_are(): void
    {
        $photo = $this->upload($this->editor, $this->piece, $this->samples->jpeg(1200, 800));
        $other = $this->upload($this->editor, $this->piece, $this->samples->jpeg(800, 800));
        $thumbnail = $this->render($this->thumbnailOf($this->piece, $photo));
        $publisher = app(PhotoPublisher::class);
        $isPublic = function () use ($thumbnail, $publisher): bool {
            $thumbnail->refresh();
            $files = $this->publicDisk()->exists("photos/{$thumbnail->public_token}/large.webp");
            $this->assertSame($files, $publisher->thumbnailUrl($thumbnail, 'large') !== null, 'the address and the files disagree');
            // Whatever is public is a photograph's or this thumbnail's: nothing else.
            $this->assertCount(($files ? 3 : 0) + 3 * Photograph::query()->where('artwork_id', $this->piece->id)->get()->filter($publisher->shouldBePublic(...))->count(), $this->publicFiles());

            return $files;
        };
        $version = fn (): int => (int) $this->piece->refresh()->lock_version;

        $this->assertFalse($isPublic(), 'a draft');

        $this->piece->publish();
        $this->assertTrue($isPublic(), 'on the site');
        $token = $thumbnail->refresh()->public_token;

        $this->piece->refresh()->unpublish();
        $this->assertFalse($isPublic(), 'taken off the site');
        $this->assertNotSame($token, $thumbnail->refresh()->public_token, 'an address once public is not used again');

        $this->piece->refresh()->publish();
        $this->assertTrue($isPublic());
        $this->piece->refresh()->archive();
        $this->assertFalse($isPublic(), 'hidden');

        $this->piece->refresh()->publish();
        $this->piece->refresh()->delete();
        $this->assertFalse($isPublic(), 'in the trash');
        $this->piece->refresh()->restore();
        $this->assertTrue($isPublic(), 'restored');

        app(RemovePhoto::class)($this->piece->refresh(), $version(), $photo);
        $this->assertFalse($isPublic(), 'its source removed');
        app(RestorePhoto::class)($this->piece->refresh(), $version(), $photo->refresh());
        $this->assertTrue($isPublic(), 'its source restored');

        $photo->forceFill(['state' => PhotoState::Staged])->save();
        $publisher->sync($photo);
        $this->assertFalse($isPublic(), 'its source staged');
        $photo->forceFill(['state' => PhotoState::Live])->save();
        $publisher->sync($photo);
        $this->assertTrue($isPublic());

        // Moved to another photograph, not made again yet: the earlier
        // files serve only while the photograph they were cut from is public.
        $this->thumbnailOf($this->piece, $other);
        $publisher->syncThumbnail($this->piece->id);
        $this->assertTrue($isPublic());
        app(RemovePhoto::class)($this->piece->refresh(), $version(), $photo->refresh());
        $this->assertFalse($isPublic(), 'the photograph the files were cut from removed');
    }

    // The sweepers -------------------------------------------------------------

    public function test_reconcile_keeps_a_thumbnail_restores_its_missing_files_and_removes_what_should_not_be_public(): void
    {
        $photo = $this->upload($this->editor, $this->piece, $this->samples->jpeg(1200, 800));
        $this->piece->publish();
        $thumbnail = $this->render($this->thumbnailOf($this->piece, $photo));
        $token = $thumbnail->public_token;

        $draft = Artwork::factory()->create();
        $hidden = $this->render($this->thumbnailOf($draft, $this->upload($this->editor, $draft)));

        $this->publicDisk()->delete("photos/{$token}/medium.webp");
        $this->publicDisk()->put("photos/{$token}/full.webp", 'a stray in its folder');
        $this->publicDisk()->put("photos/{$hidden->public_token}/large.webp", 'leaked');
        $this->publicDisk()->put('photos/0123456789abcdef0123456789abcdef/large.webp', 'stray');

        $this->artisan('photos:reconcile')->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ["photos/{$token}/small.webp", "photos/{$token}/medium.webp", "photos/{$token}/large.webp"],
            $this->publicFilesOfThumbnail($thumbnail),
        );
        $this->assertSame($token, $thumbnail->refresh()->public_token);
        $this->assertCount(6, $this->publicFiles());

        // Again: nothing to do.
        $this->artisan('photos:reconcile')->expectsOutputToContain('Thumbnails asked for again: 0.')->assertSuccessful();
        $this->assertCount(6, $this->publicFiles());
        $this->assertCount(3, $this->publicFilesOf($photo));
    }

    public function test_reconcile_asks_again_for_a_thumbnail_whose_files_are_lost_or_out_of_date(): void
    {
        $photo = $this->upload($this->editor, $this->piece, $this->samples->jpeg(1200, 800));
        $thumbnail = $this->render($this->thumbnailOf($this->piece, $photo));

        $this->derivativesDisk()->delete("thumbnails/{$this->piece->id}/medium.webp");
        $this->artisan('photos:reconcile')->expectsOutputToContain('Thumbnails asked for again: 1.')->assertSuccessful();
        $this->assertCount(3, $this->privateFiles());

        // Wider widths in configuration: out of date, made again.
        config(['photos.thumbnails.widths.large' => 500]);
        $this->assertFalse($thumbnail->refresh()->isCurrent());
        $this->artisan('photos:reconcile')->expectsOutputToContain('Thumbnails asked for again: 1.')->assertSuccessful();
        $this->assertSame(500, $thumbnail->refresh()->renderedSizes()['large']['width']);
        $this->assertTrue($thumbnail->isCurrent());
    }

    public function test_clean_temp_keeps_thumbnails_and_removes_only_strays(): void
    {
        $photo = $this->upload($this->editor, $this->piece, $this->samples->jpeg(1200, 800));
        $this->render($this->thumbnailOf($this->piece, $photo));
        $folder = "thumbnails/{$this->piece->id}";
        $disk = $this->derivativesDisk();

        $disk->put('thumbnails/999999/large.webp', 'of no piece');
        $disk->put("{$folder}/huge.webp", 'a size no longer made');
        $disk->put('thumbnails/loose.webp', 'loose');
        $disk->put("{$folder}/large.webp.partial-abcdefgh", 'being written now');
        $disk->put("{$folder}/small.webp.partial-old", 'left half-written');
        touch($disk->path("{$folder}/small.webp.partial-old"), now()->subDays(3)->getTimestamp());

        $this->artisan('photos:clean-temp')->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ["{$folder}/small.webp", "{$folder}/medium.webp", "{$folder}/large.webp", "{$folder}/large.webp.partial-abcdefgh"],
            $this->privateFiles(),
        );
        // The photograph's own sizes are where they were.
        $this->assertCount(3, $disk->allFiles((string) $photo->id));
        $this->assertSame($photo->checksum_sha256, $this->sourceChecksum($photo));

        // A piece whose thumbnail was removed keeps nothing.
        ArtworkThumbnail::query()->where('artwork_id', $this->piece->id)->delete();
        $this->artisan('photos:clean-temp')->assertSuccessful();
        $this->assertSame([], $this->privateFiles());
        $this->assertCount(3, $disk->allFiles((string) $photo->id));
    }

    public function test_regenerate_makes_thumbnails_again_of_the_photographs_it_is_asked_for(): void
    {
        $photo = $this->upload($this->editor, $this->piece, $this->samples->jpeg(1200, 800));
        $this->piece->publish();
        $thumbnail = $this->render($this->thumbnailOf($this->piece, $photo));
        $token = $thumbnail->public_token;
        $other = Artwork::factory()->create();
        $untouched = $this->render($this->thumbnailOf($other, $this->upload($this->editor, $other)));
        $untouchedAt = $untouched->rendered_at;

        $this->travel(5)->minutes();
        config(['photos.thumbnails.widths' => ['small' => 200, 'large' => 500]]);

        $this->artisan('photos:regenerate', ['--photo' => [$photo->id], '--now' => true])
            ->expectsOutputToContain('1 photographs and 1 thumbnails')
            ->assertSuccessful();

        $thumbnail->refresh();
        $this->assertSame(['small', 'large'], array_keys($thumbnail->renderedSizes()));
        $this->assertSame(500, $thumbnail->renderedSizes()['large']['width']);
        $this->assertNotSame($token, $thumbnail->public_token);
        $this->assertEqualsCanonicalizing(
            ["photos/{$thumbnail->public_token}/small.webp", "photos/{$thumbnail->public_token}/large.webp"],
            $this->publicFilesOfThumbnail($thumbnail),
        );
        $this->assertTrue($untouchedAt?->eq($untouched->refresh()->rendered_at));

        // On the queue (run at once in tests), for a piece and for everything.
        $this->artisan('photos:regenerate', ['--artwork' => $other->id])->expectsOutputToContain('1 thumbnails on the queue')->assertSuccessful();
        $this->assertSame(['small', 'large'], array_keys($untouched->refresh()->renderedSizes()));
        $this->artisan('photos:regenerate', ['--all' => true])->expectsOutputToContain('2 thumbnails on the queue')->assertSuccessful();
        $this->assertSame(SizesState::Ready, $thumbnail->refresh()->render_state);
    }

    public function test_a_thumbnail_that_cannot_be_made_says_why_and_keeps_what_it_had(): void
    {
        $photo = $this->upload($this->editor, $this->piece, $this->samples->jpeg(1200, 800));
        $this->piece->publish();
        $thumbnail = $this->thumbnailOf($this->piece, $photo);

        // The source gone missing (only ever outside the application).
        Storage::disk('originals')->move($photo->source_path, 'moved-away.jpg');
        GenerateThumbnail::dispatch($this->piece->id);

        $thumbnail->refresh();
        $this->assertSame(SizesState::Failed, $thumbnail->render_state);
        $this->assertSame('missing', $thumbnail->render_error);
        $this->assertSame([], $this->privateFiles());

        Storage::disk('originals')->move('moved-away.jpg', $photo->source_path);
        GenerateThumbnail::queueFor($thumbnail);
        $thumbnail->refresh();
        $this->assertSame(SizesState::Ready, $thumbnail->render_state);
        $this->assertNull($thumbnail->render_error);
        $token = $thumbnail->public_token;

        // A new crop that cannot be made: the earlier one stays, and public.
        Storage::disk('originals')->move($photo->source_path, 'moved-away.jpg');
        $thumbnail = $this->thumbnailOf($this->piece, $photo, ['x' => 0.0, 'y' => 0.0, 'width' => 0.5, 'height' => 0.5]);
        GenerateThumbnail::queueFor($thumbnail);

        $thumbnail->refresh();
        $this->assertSame(SizesState::Ready, $thumbnail->render_state);
        $this->assertSame('missing', $thumbnail->render_error);
        $this->assertFalse($thumbnail->isCurrent());
        $this->assertSame($token, $thumbnail->public_token);
        $this->assertCount(3, $this->publicFilesOfThumbnail($thumbnail));
    }
}
