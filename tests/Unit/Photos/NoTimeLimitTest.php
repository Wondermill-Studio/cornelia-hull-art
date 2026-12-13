<?php

namespace Tests\Unit\Photos;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ImageMagick's time limit counts for the whole PHP process, from a moment
 * that differs between its versions. Once set, it stopped every image made
 * later in a long test run on CI, and would do the same in a long-running
 * worker. Nothing in the application or its tests may set it.
 */
final class NoTimeLimitTest extends TestCase
{
    #[Test]
    public function nothing_sets_the_image_librarys_time_limit(): void
    {
        $found = [];

        foreach ([app_path(), base_path('tests'), config_path()] as $folder) {
            foreach (File::allFiles($folder) as $file) {
                if ($file->getRealPath() === __FILE__) {
                    continue;
                }

                if (str_contains($file->getContents(), 'RESOURCETYPE_'.'TIME')) {
                    $found[] = $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $found);
    }
}
