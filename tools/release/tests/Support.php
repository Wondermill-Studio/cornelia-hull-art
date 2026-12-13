<?php

declare(strict_types=1);

namespace Release\Tests;

use Release\Core\Extractor;
use Release\Core\TarWriter;

/** Temporary folders, a minimal release tree, and hand-made archives. */
final class Support
{
    /** @var list<string> */
    private static array $made = [];

    public static function tempDir(): string
    {
        $dir = sys_get_temp_dir().'/release-test-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        self::$made[] = $dir;

        return $dir;
    }

    public static function cleanUp(): void
    {
        foreach (self::$made as $dir) {
            Extractor::remove($dir);
        }

        self::$made = [];
    }

    /** @param array<string, string> $files path => contents; a path ending in / is a folder */
    public static function tree(string $root, array $files): void
    {
        foreach ($files as $path => $contents) {
            if (str_ends_with($path, '/')) {
                @mkdir($root.'/'.$path, 0755, true);

                continue;
            }

            @mkdir(dirname($root.'/'.$path), 0755, true);
            file_put_contents($root.'/'.$path, $contents);
            chmod($root.'/'.$path, 0644);
        }
    }

    /** The smallest build folder the package policy accepts. */
    public static function releaseTree(): string
    {
        $root = self::tempDir().'/source';
        mkdir($root, 0755);

        self::tree($root, [
            'artisan' => "<?php\n// artisan\n",
            'composer.json' => '{"require":{"php":"^8.4"}}',
            'composer.lock' => '{"packages":[]}',
            'app/Models/Artwork.php' => "<?php\n",
            'bootstrap/app.php' => "<?php\n",
            'bootstrap/providers.php' => "<?php\n",
            'bootstrap/cache/.gitignore' => "*\n!.gitignore\n",
            'bootstrap/cache/packages.php' => "<?php return [];\n",
            'bootstrap/cache/services.php' => "<?php return [];\n",
            'config/app.php' => "<?php return [];\n",
            'database/migrations/2026_01_01_000000_create_artworks_table.php' => "<?php // one\n",
            'database/migrations/2026_01_02_000000_create_photographs_table.php' => "<?php // two\n",
            'database/seeders/DatabaseSeeder.php' => "<?php\n",
            'database/factories/ArtworkFactory.php' => "<?php // not in a release\n",
            'lang/en.json' => '{}',
            'public/index.php' => "<?php\n",
            'public/.htaccess' => "RewriteEngine On\n",
            'public/build/manifest.json' => '{}',
            'public/build/assets/app-abc123.js' => 'console.log(1);',
            'resources/views/app.blade.php' => '<html></html>',
            'resources/js/app.tsx' => '// not in a release',
            'routes/web.php' => "<?php\n",
            'vendor/autoload.php' => "<?php\n",
            'vendor/composer/installed.json' => '{"packages":[],"dev":false,"dev-package-names":[]}',
            'tests/ExampleTest.php' => "<?php // not in a release\n",
            'docs/notes.md' => 'not in a release',
        ]);
        chmod($root.'/artisan', 0755);

        return $root;
    }

    /** @param list<string> $blocks raw tar bytes, joined and gzip-compressed */
    public static function rawArchive(array $blocks, bool $end = true): string
    {
        $file = self::tempDir().'/raw.tar.gz';
        $tar = implode('', $blocks).($end ? str_repeat("\0", 1024) : '');
        file_put_contents($file, (string) gzencode($tar, 9));

        return $file;
    }

    /**
     * A header block, with any field overwritten and the checksum recomputed unless $checksum is false.
     *
     * @param  array<int, string>  $overrides  byte offset => bytes
     */
    public static function header(string $path, string $type = '0', int $mode = 0644, int $size = 0, array $overrides = [], bool $checksum = true): string
    {
        $header = TarWriter::header($path, $type, $mode, $size, 1_700_000_000);

        foreach ($overrides as $offset => $bytes) {
            $header = substr_replace($header, $bytes, $offset, strlen($bytes));
        }

        if ($checksum) {
            $header = substr_replace($header, str_repeat(' ', 8), 148, 8);
            $sum = array_sum(array_map('ord', str_split($header)));
            $header = substr_replace($header, sprintf('%06o', $sum)."\0 ", 148, 8);
        }

        return $header;
    }

    /** File contents padded to whole blocks. */
    public static function body(string $contents): string
    {
        $pad = (512 - strlen($contents) % 512) % 512;

        return $contents.str_repeat("\0", $pad);
    }
}
