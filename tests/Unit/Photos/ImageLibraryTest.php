<?php

namespace Tests\Unit\Photos;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * ImageMagick's time limit counts for the whole process from when it was
 * last set, so an image made outside App\Photos\Conversion\ImageLibrary,
 * which restarts the count, can end PHP long after a conversion. This keeps
 * the extension behind that one entry point.
 */
class ImageLibraryTest extends TestCase
{
    private const LIBRARY = 'app/Photos/Conversion/ImageLibrary.php';

    /** Receives every image from ImageLibrary; may use the extension's types and constants. */
    private const CONVERTER = 'app/Photos/Conversion/PhotoConverter.php';

    public function test_only_the_library_and_the_converter_name_imagick_in_app(): void
    {
        $offenders = array_values(array_filter(
            $this->phpFiles('app'),
            fn (string $file): bool => ! in_array($file, [self::LIBRARY, self::CONVERTER], true)
                && preg_match('/\bImagick\w*\b/', $this->code($file)) === 1,
        ));

        $this->assertSame([], $offenders, 'Only ImageLibrary and PhotoConverter may use Imagick. Go through ImageLibrary::open().');
    }

    public function test_only_the_library_makes_images_or_sets_limits(): void
    {
        $offenders = [];

        foreach ([...$this->phpFiles('app'), ...$this->phpFiles('tests/Support')] as $file) {
            if ($file === self::LIBRARY) {
                continue;
            }

            if (preg_match('/new\s+\\\\?Imagick\s*[;(]|Imagick::setResourceLimit/', $this->code($file)) === 1) {
                $offenders[] = $file;
            }
        }

        $this->assertSame([], $offenders, 'Make images with ImageLibrary::open() and set limits with ImageLibrary::limit().');
    }

    public function test_the_check_sees_what_it_looks_for(): void
    {
        $this->assertSame(1, preg_match('/new\s+\\\\?Imagick\s*[;(]/', '$image = new Imagick;'));
        $this->assertSame(1, preg_match('/new\s+\\\\?Imagick\s*[;(]/', '$image = new \\Imagick($path);'));
        $this->assertSame(0, preg_match('/new\s+\\\\?Imagick\s*[;(]/', 'new ImagickPixel("white");'));
        $this->assertContains(self::LIBRARY, $this->phpFiles('app'));
        $this->assertContains(self::CONVERTER, $this->phpFiles('app'));
    }

    /**
     * @return list<string> Paths relative to the project, of every PHP file under $directory.
     */
    private function phpFiles(string $directory): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        sort($files);

        return $files;
    }

    /** The file without its comments, which may name the extension freely. */
    private function code(string $file): string
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 3).'/'.$file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
