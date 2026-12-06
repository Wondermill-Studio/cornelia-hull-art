<?php

namespace Tests\Unit\Photos;

use App\Photos\Conversion\ImageLibrary;
use Imagick;
use PHPUnit\Framework\TestCase;
use Tests\Support\Photos\SyntheticPhotos;

/**
 * The sample photographs can still be drawn long after the converter last
 * set ImageMagick's time limit in the same process (the limit counts from
 * when it was set, for the whole process), as happens late in a full test
 * run. Without the restart in ImageLibrary::open() this ends PHP with
 * "time limit exceeded".
 */
class SyntheticPhotosTest extends TestCase
{
    public function test_a_sample_is_drawn_after_the_time_limit_set_by_a_conversion_has_passed(): void
    {
        if (! defined(Imagick::class.'::RESOURCETYPE_TIME')) {
            $this->markTestSkipped('This build of Imagick has no time limit.');
        }

        $before = Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME);
        $samples = new SyntheticPhotos;

        try {
            // As PhotoConverter::applyLimits() leaves it, but shorter, and
            // then a conversion: the count starts with the first image.
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, 1);
            $converted = ImageLibrary::open();
            $converted->newImage(8, 8, 'white');
            $converted->resizeImage(4, 4, Imagick::FILTER_LANCZOS, 1);
            $converted->clear();
            sleep(2);

            $this->assertFileExists($samples->jpeg(40, 30));
        } finally {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, $before);
            $samples->cleanUp();
        }
    }
}
