<?php

namespace Tests\Feature\Photos;

use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\ImageLibrary;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\Upload\FileSniffer;
use Imagick;
use Tests\Support\Photos\SyntheticPhotos;
use Tests\TestCase;

/**
 * The image work of plan section 6, "Derivatives", on synthetic samples
 * (section 13): every accepted image comes out whole, the right way up,
 * uncropped, undistorted, not enlarged, in sRGB and without metadata.
 */
class PhotoConverterTest extends TestCase
{
    private SyntheticPhotos $samples;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        $this->samples = new SyntheticPhotos;
        $this->out = sys_get_temp_dir().'/converter-test-'.bin2hex(random_bytes(6));
        mkdir($this->out);
    }

    protected function tearDown(): void
    {
        $this->samples->cleanUp();
        array_map(unlink(...), glob($this->out.'/*') ?: []);
        rmdir($this->out);

        parent::tearDown();
    }

    private function converter(): PhotoConverter
    {
        return new PhotoConverter(ConversionOptions::fromConfig());
    }

    private function open(string $name): Imagick
    {
        $image = ImageLibrary::open();
        $image->readImage($this->out.'/'.$name.'.webp');

        return $image;
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: float}
     */
    private function pixel(Imagick $image, int $x, int $y): array
    {
        $c = $image->getImagePixelColor($x, $y)->getColor();

        return [(int) $c['r'], (int) $c['g'], (int) $c['b'], (float) $c['a']];
    }

    private function assertRedTopLeftGreenBottomRight(Imagick $image): void
    {
        [$r, $g, $b] = $this->pixel($image, 3, 3);
        $this->assertTrue($r > 200 && $g < 60 && $b < 60, "Top-left should be red, was {$r},{$g},{$b}.");

        [$r, $g, $b] = $this->pixel($image, $image->getImageWidth() - 4, $image->getImageHeight() - 4);
        $this->assertTrue($g > 120 && $r < 60 && $b < 60, "Bottom-right should be green, was {$r},{$g},{$b}.");
    }

    public function test_every_size_is_webp_fitted_inside_its_bound_keeping_the_shape(): void
    {
        $result = $this->converter()->convert($this->samples->jpeg(3000, 2000), FileSniffer::JPEG, $this->out);

        $this->assertSame(3000, $result->width);
        $this->assertSame(2000, $result->height);
        $this->assertSame(['thumbnail', 'gallery', 'full'], array_keys($result->sizes));

        foreach (['thumbnail' => [480, 320], 'gallery' => [1200, 800], 'full' => [2400, 1600]] as $name => [$width, $height]) {
            $image = $this->open($name);
            $this->assertSame('WEBP', $image->getImageFormat());
            $this->assertSame([$width, $height], [$image->getImageWidth(), $image->getImageHeight()]);
            $this->assertSame(['width' => $width, 'height' => $height], array_intersect_key($result->sizes[$name], ['width' => 0, 'height' => 0]));
            $this->assertSame(filesize($this->out."/{$name}.webp"), $result->sizes[$name]['bytes']);
            $this->assertRedTopLeftGreenBottomRight($image);
        }
    }

    public function test_a_small_photograph_is_never_enlarged_and_records_its_true_size(): void
    {
        $result = $this->converter()->convert($this->samples->jpeg(400, 300), FileSniffer::JPEG, $this->out);

        foreach (['thumbnail', 'gallery', 'full'] as $name) {
            $image = $this->open($name);
            $this->assertSame([400, 300], [$image->getImageWidth(), $image->getImageHeight()], $name);
            $this->assertSame(400, $result->sizes[$name]['width']);
            $this->assertSame(300, $result->sizes[$name]['height']);
        }
    }

    public function test_a_size_between_bounds_is_only_shrunk_where_it_must_be(): void
    {
        $this->converter()->convert($this->samples->png(1800, 900), FileSniffer::PNG, $this->out);

        $this->assertSame([480, 240], [$this->open('thumbnail')->getImageWidth(), $this->open('thumbnail')->getImageHeight()]);
        $this->assertSame([1200, 600], [$this->open('gallery')->getImageWidth(), $this->open('gallery')->getImageHeight()]);
        $this->assertSame([1800, 900], [$this->open('full')->getImageWidth(), $this->open('full')->getImageHeight()]);
    }

    public function test_very_wide_and_very_tall_pieces_are_whole_and_undistorted(): void
    {
        // Wider than the widest piece in the archive (4.26:1), and taller than the tallest (0.48).
        foreach ([[4400, 1000], [500, 2000]] as [$width, $height]) {
            $result = $this->converter()->convert($this->samples->jpeg($width, $height), FileSniffer::JPEG, $this->out);

            foreach (['thumbnail' => 480, 'gallery' => 1200, 'full' => 2400] as $name => $bound) {
                $image = $this->open($name);
                $w = $image->getImageWidth();
                $h = $image->getImageHeight();
                $this->assertSame(min($bound, max($width, $height)), max($w, $h), "{$width}x{$height} {$name}");
                $this->assertEqualsWithDelta($width / $height, $w / $h, 0.02, "{$width}x{$height} {$name} changed shape.");
                $this->assertSame([$w, $h], [$result->sizes[$name]['width'], $result->sizes[$name]['height']]);
                $this->assertRedTopLeftGreenBottomRight($image);
            }
        }
    }

    public function test_the_orientation_flag_is_applied_then_dropped(): void
    {
        // Stored 400x600 on its side, flag 6: upright it is 600x400.
        $result = $this->converter()->convert($this->samples->jpegWithMetadata(600, 400, 6), FileSniffer::JPEG, $this->out);

        $this->assertSame([600, 400], [$result->width, $result->height]);

        foreach (['thumbnail', 'gallery', 'full'] as $name) {
            $image = $this->open($name);
            $this->assertGreaterThan($image->getImageHeight(), $image->getImageWidth(), "{$name} is not upright.");
            $this->assertRedTopLeftGreenBottomRight($image);
            $this->assertContains($image->getImageOrientation(), [Imagick::ORIENTATION_UNDEFINED, Imagick::ORIENTATION_TOPLEFT]);
        }
    }

    public function test_an_invalid_orientation_flag_counts_as_normal(): void
    {
        foreach ([0, 9, 65535] as $flag) {
            $result = $this->converter()->convert($this->samples->jpegWithOrientation($flag, 600, 400), FileSniffer::JPEG, $this->out);

            $this->assertSame([600, 400], [$result->width, $result->height], "flag {$flag}");
            $this->assertRedTopLeftGreenBottomRight($this->open('full'));
        }
    }

    public function test_location_camera_serial_author_and_software_are_not_carried_over(): void
    {
        $source = $this->samples->jpegWithMetadata();

        // The sample really carries them.
        $exif = exif_read_data($source, null, true);
        $this->assertIsArray($exif);
        $this->assertArrayHasKey('GPS', $exif);
        $this->assertSame('Model SYN-1', $exif['IFD0']['Model'] ?? null);
        $this->assertStringContainsString('SERIAL-0042-SYN', (string) file_get_contents($source));
        $this->assertStringContainsString('Synthetic Author', (string) file_get_contents($source));

        $this->converter()->convert($source, FileSniffer::JPEG, $this->out);

        foreach (['thumbnail', 'gallery', 'full'] as $name) {
            $bytes = (string) file_get_contents($this->out."/{$name}.webp");

            foreach (['Synthetic', 'SYN-1', 'SERIAL-0042', 'Exif', 'http://ns.adobe.com', 'xpacket'] as $needle) {
                $this->assertStringNotContainsString($needle, $bytes, "{$name} still holds {$needle}.");
            }

            foreach ($this->riffChunks($bytes) as $chunk) {
                $this->assertNotContains($chunk, ['EXIF', 'XMP ', 'ICCP'], "{$name} has a {$chunk} chunk.");
            }

            $image = $this->open($name);
            $this->assertSame([], $image->getImageProfiles('*', false));
            $this->assertSame([], array_filter(array_keys($image->getImageProperties('*')), fn (string $key) => ! str_starts_with($key, 'date:')));
        }
    }

    public function test_a_photograph_with_a_display_p3_profile_is_converted_to_srgb(): void
    {
        $this->converter()->convert($this->samples->displayP3Patch(), FileSniffer::JPEG, $this->out);

        // Display P3 (200, 80, 60) is about (216, 69, 50) in sRGB; taken as
        // sRGB without conversion it would stay (200, 80, 60).
        [$r, $g, $b] = $this->pixel($this->open('thumbnail'), 20, 20);
        $this->assertEqualsWithDelta(216, $r, 4);
        $this->assertEqualsWithDelta(69, $g, 4);
        $this->assertEqualsWithDelta(50, $b, 4);
    }

    public function test_a_photograph_with_a_wide_gamut_profile_is_converted_to_srgb(): void
    {
        $this->converter()->convert($this->samples->wideGamutPatch(), FileSniffer::JPEG, $this->out);

        // Adobe RGB (1998) (200, 80, 60) is about (230, 79, 56) in sRGB.
        [$r, $g, $b] = $this->pixel($this->open('thumbnail'), 20, 20);
        $this->assertEqualsWithDelta(230, $r, 4);
        $this->assertEqualsWithDelta(79, $g, 4);
        $this->assertEqualsWithDelta(56, $b, 4);
    }

    public function test_a_photograph_without_a_profile_is_taken_as_srgb(): void
    {
        $image = ImageLibrary::open();
        $image->newImage(300, 200, new \ImagickPixel('rgb(200,80,60)'));
        $image->setImageFormat('jpeg');
        $image->setImageCompressionQuality(95);
        $path = $this->out.'/untagged.jpg';
        $image->writeImage($path);

        $this->converter()->convert($path, FileSniffer::JPEG, $this->out);

        [$r, $g, $b] = $this->pixel($this->open('thumbnail'), 20, 20);
        $this->assertEqualsWithDelta(200, $r, 4);
        $this->assertEqualsWithDelta(80, $g, 4);
        $this->assertEqualsWithDelta(60, $b, 4);
    }

    public function test_transparency_is_kept(): void
    {
        $this->converter()->convert($this->samples->pngWithAlpha(600, 400), FileSniffer::PNG, $this->out);

        $full = $this->open('full');
        $this->assertSame(0.0, $this->pixel($full, 300, 200)[3], 'The transparent ground became opaque.');
        $this->assertSame(1.0, $this->pixel($full, 3, 3)[3]);
    }

    public function test_webp_sources_are_converted(): void
    {
        $result = $this->converter()->convert($this->samples->webp(1600, 1200), FileSniffer::WEBP, $this->out);

        $this->assertSame([1600, 1200], [$result->width, $result->height]);
        $this->assertSame([1200, 900], [$result->sizes['gallery']['width'], $result->sizes['gallery']['height']]);
        $this->assertRedTopLeftGreenBottomRight($this->open('full'));
    }

    public function test_the_source_file_is_only_read(): void
    {
        $source = $this->samples->jpegWithMetadata();
        $before = hash_file('sha256', $source);
        $modified = filemtime($source);

        $this->converter()->convert($source, FileSniffer::JPEG, $this->out);

        $this->assertSame($before, hash_file('sha256', $source));
        $this->assertSame($modified, filemtime($source));
    }

    public function test_files_that_cannot_be_read_fail_with_a_reason_and_write_nothing(): void
    {
        $cases = [
            [$this->samples->corruptJpeg(), FileSniffer::JPEG],
            [$this->samples->truncated($this->samples->png(800, 600)), FileSniffer::PNG],
            [$this->samples->truncated($this->samples->webp(800, 600)), FileSniffer::WEBP],
            [$this->out.'/does-not-exist.jpg', FileSniffer::JPEG],
        ];

        foreach ($cases as [$path, $kind]) {
            try {
                $this->converter()->convert($path, $kind, $this->out);
                $this->fail("{$path} was converted.");
            } catch (ConversionFailed $failed) {
                $this->assertContains($failed->reason, ['unreadable', 'missing']);
                $this->assertSame([], glob($this->out.'/*.webp'));
            }
        }
    }

    public function test_the_library_is_held_to_the_configured_width_height_and_area(): void
    {
        $limits = [
            'RESOURCETYPE_AREA' => 'photos.conversion.area_pixels',
            'RESOURCETYPE_WIDTH' => 'photos.conversion.width_pixels',
            'RESOURCETYPE_HEIGHT' => 'photos.conversion.height_pixels',
        ];
        $source = $this->samples->png(800, 600);
        $configured = config('photos.conversion');

        try {
            config(['photos.conversion.area_pixels' => 1_000_000, 'photos.conversion.width_pixels' => 700, 'photos.conversion.height_pixels' => 5000]);

            foreach (['convert', 'assertDecodes'] as $method) {
                try {
                    $method === 'convert'
                        ? $this->converter()->convert($source, FileSniffer::PNG, $this->out)
                        : $this->converter()->assertDecodes($source, FileSniffer::PNG);
                    $this->fail("{$method}() read an image wider than the configured width.");
                } catch (ConversionFailed $failed) {
                    $this->assertSame('too_big', $failed->reason, $method);
                }

                foreach ($limits as $constant => $setting) {
                    $this->assertSame((int) config($setting), (int) Imagick::getResourceLimit((int) constant(Imagick::class.'::'.$constant)), "{$method}: {$constant}");
                }
            }

            $this->assertSame([], glob($this->out.'/*.webp'));
        } finally {
            // The limits are the process's: put the configured ones back.
            config(['photos.conversion' => $configured]);
            $this->converter()->assertDecodes($this->samples->png(10, 10), FileSniffer::PNG);
        }
    }

    public function test_the_polyglot_tail_does_not_reach_the_sizes(): void
    {
        $this->converter()->convert($this->samples->polyglot(), FileSniffer::JPEG, $this->out);

        foreach (['thumbnail', 'gallery', 'full'] as $name) {
            $bytes = (string) file_get_contents($this->out."/{$name}.webp");
            $this->assertStringNotContainsString('<?php', $bytes);
            $this->assertStringNotContainsString('<script', $bytes);
        }
    }

    /**
     * @return list<string>
     */
    private function riffChunks(string $bytes): array
    {
        $chunks = [];

        for ($offset = 12; $offset + 8 <= strlen($bytes);) {
            $chunks[] = substr($bytes, $offset, 4);
            $size = unpack('V', substr($bytes, $offset + 4, 4))[1];
            $offset += 8 + $size + ($size % 2);
        }

        return $chunks;
    }
}
