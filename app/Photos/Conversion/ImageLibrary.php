<?php

namespace App\Photos\Conversion;

use Imagick;
use ImagickDraw;

/**
 * The one way into ImageMagick. Every image is made by open(), and the
 * resource limits are set by limit(), here and nowhere else.
 *
 * No time limit is set. ImageMagick's time limit counts for the whole PHP
 * process, from a moment that differs between its versions, not per image:
 * in a long-running worker, or a long test run, it stops every later image
 * as "time limit exceeded". A conversion is bounded instead by the pixel
 * and memory limits here and by the job's own timeout
 * (`photos.generation.timeout`).
 *
 * tests/Unit/Photos/ImageLibraryTest.php checks that no other file in app/ makes
 * an image or sets a limit, and that only PhotoConverter (which receives
 * its images from here) otherwise names the extension.
 */
final class ImageLibrary
{
    /**
     * A new, empty image.
     */
    public static function open(): Imagick
    {
        return new Imagick;
    }

    /**
     * A new, empty set of drawing instructions, for an image from open().
     * Only the sample pictures of `demo:artwork` draw (App\Demo\SamplePainter).
     */
    public static function drawing(): ImagickDraw
    {
        return new ImagickDraw;
    }

    /**
     * Sets ImageMagick's resource limits for the conversions that follow.
     * A limit of 0 or less leaves that resource as the host's policy has it.
     */
    public static function limit(ConversionOptions $options): void
    {
        $limits = [
            Imagick::RESOURCETYPE_AREA => $options->areaPixels,
            Imagick::RESOURCETYPE_MEMORY => $options->memoryBytes,
            Imagick::RESOURCETYPE_MAP => $options->mapBytes,
            Imagick::RESOURCETYPE_DISK => $options->diskBytes,
            Imagick::RESOURCETYPE_THREAD => $options->threads,
        ];

        // Older builds of the extension lack these; the host's policy then
        // still bounds them.
        foreach (['RESOURCETYPE_WIDTH' => $options->widthPixels, 'RESOURCETYPE_HEIGHT' => $options->heightPixels] as $name => $value) {
            if (defined(Imagick::class.'::'.$name)) {
                $limits[(int) constant(Imagick::class.'::'.$name)] = $value;
            }
        }

        foreach ($limits as $type => $value) {
            if ($value > 0) {
                Imagick::setResourceLimit($type, $value);
            }
        }
    }
}
