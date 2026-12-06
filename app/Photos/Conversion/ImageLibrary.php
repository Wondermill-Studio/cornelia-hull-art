<?php

namespace App\Photos\Conversion;

use Imagick;

/**
 * The one way into ImageMagick. Every image is made by open(), and the
 * resource limits are set by limit(), here and nowhere else.
 *
 * Why it matters: ImageMagick's time limit counts for the whole PHP process
 * from when it was last set, not per image. PhotoConverter sets it before
 * each conversion; any image made more than that many seconds later (a
 * long-running queue worker, a later test in the same run) would be
 * stopped as "time limit exceeded", which ends PHP. open() sets the same
 * limit again before each image, which starts the count afresh and changes
 * nothing else.
 *
 * tests/Unit/Photos/ImageLibraryTest.php checks that no other file in app/ makes
 * an image or sets a limit, and that only PhotoConverter (which receives
 * its images from here) otherwise names the extension.
 */
final class ImageLibrary
{
    /**
     * A new, empty image, with ImageMagick's clock started afresh.
     */
    public static function open(): Imagick
    {
        self::restartClock();

        return new Imagick;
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
        foreach (['RESOURCETYPE_TIME' => $options->timeSeconds, 'RESOURCETYPE_WIDTH' => $options->widthPixels, 'RESOURCETYPE_HEIGHT' => $options->heightPixels] as $name => $value) {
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

    /**
     * Starts the time limit's count afresh by setting it to what it is.
     */
    public static function restartClock(): void
    {
        if (defined(Imagick::class.'::RESOURCETYPE_TIME')) {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME));
        }
    }
}
