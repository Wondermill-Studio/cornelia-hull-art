<?php

declare(strict_types=1);

namespace Release\Tests\Artifact;

use PHPUnit\Framework\TestCase;
use Release\Artifact\Inspector;
use Release\Artifact\PackagePolicy;
use Release\Artifact\Packager;
use Release\Artifact\Release;
use Release\Core\ArchiveError;
use Release\Core\Entry;
use Release\Tests\Support;

final class PackagerTest extends TestCase
{
    public const string COMMIT = '1bc7047954483066dde7eb60330eac9b81dbfe36481681d24bb1bce7a649fce0';

    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    public static function package(string $root, ?string $output = null): Release
    {
        return (new Packager)->package(
            $root,
            $output ?? Support::tempDir(),
            self::COMMIT,
            1_797_000_000,
            ['tool' => 'test'],
            ['php' => '^8.4', 'extensions' => ['ext-json']],
            ['package-lock.json' => hash('sha256', 'npm')],
        );
    }

    public function test_it_takes_what_the_policy_lists_and_nothing_else(): void
    {
        $root = Support::releaseTree();
        Support::tree($root, [
            '.env' => 'APP_KEY=secret',
            'config/.env.production' => 'secret',
            'public/hot' => 'http://localhost:5173',
            'public/build/assets/app-abc123.js.map' => '{}',
            'public/fonts-manifest.dev.json' => '{}',
            'bootstrap/cache/config.php' => '<?php return ["key" => "secret"];',
            'bootstrap/ssr/ssr.mjs' => '',
            'vendor/bin/carbon' => '#!/bin/sh',
            'storage/logs/laravel.log' => 'log',
            'node_modules/vite/index.js' => '',
        ]);

        $paths = array_map(fn (Entry $entry) => $entry->path, self::package($root)->manifest->entries);

        $this->assertContains('artisan', $paths);
        $this->assertContains('database', $paths);
        $this->assertContains('database/migrations/2026_01_01_000000_create_artworks_table.php', $paths);
        $this->assertContains('bootstrap/cache/packages.php', $paths);
        $this->assertContains('public/build/assets/app-abc123.js', $paths);
        $this->assertContains('resources/views/app.blade.php', $paths);

        foreach ($paths as $path) {
            $this->assertDoesNotMatchRegularExpression(
                '#(^|/)\.env|\.map$|^public/hot$|fonts-manifest\.dev|bootstrap/cache/config|bootstrap/ssr|vendor/bin|^storage|node_modules|^tests|^docs|factories|resources/js#',
                $path,
            );
        }
    }

    public function test_entries_are_in_order_with_folders_first_and_modes_normalised(): void
    {
        $root = Support::releaseTree();
        chmod($root.'/routes/web.php', 0600);

        $manifest = self::package($root)->manifest;
        $paths = array_map(fn (Entry $entry) => $entry->path, $manifest->entries);
        $sorted = $paths;
        sort($sorted, SORT_STRING);

        $this->assertSame($sorted, $paths);
        $this->assertSame(0755, $manifest->entry('artisan')?->mode);
        $this->assertSame(0644, $manifest->entry('routes/web.php')?->mode);
        $this->assertCount(2, $manifest->migrations);
        $this->assertSame(hash_file('sha256', $root.'/composer.lock'), $manifest->locks['composer.lock']);
        $this->assertArrayHasKey('package-lock.json', $manifest->locks);
    }

    public function test_the_same_tree_makes_the_same_archive(): void
    {
        $root = Support::releaseTree();
        $first = self::package($root);
        touch($root.'/routes/web.php', 1_000_000);
        $second = self::package($root);

        $this->assertSame($first->sha256, $second->sha256);
        $this->assertSame(hash_file('sha256', $first->archive), $first->sha256);
    }

    public function test_it_writes_the_digest_and_manifest_beside_the_archive(): void
    {
        $release = self::package(Support::releaseTree());
        $base = substr($release->archive, 0, -strlen('.tar.gz'));

        $this->assertStringEndsWith('cornelia-hull-art-20261211T144000Z-1bc704795448.tar.gz', $release->archive);
        $this->assertSame($release->sha256.'  '.basename($release->archive)."\n", file_get_contents($release->archive.'.sha256'));
        $this->assertSame($release->manifest->toJson(), file_get_contents($base.'.manifest.json'));
        $this->assertFileDoesNotExist($release->archive.'.partial');

        exec('cd '.escapeshellarg(dirname($release->archive)).' && sha256sum -c '.escapeshellarg(basename($release->archive).'.sha256').' 2>&1', $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
    }

    public function test_it_refuses_to_overwrite_a_release(): void
    {
        $root = Support::releaseTree();
        $output = Support::tempDir();
        self::package($root, $output);

        $this->expectExceptionMessage('already exists');
        self::package($root, $output);
    }

    public function test_a_symbolic_link_in_the_build_is_refused(): void
    {
        $root = Support::releaseTree();
        symlink('/etc/passwd', $root.'/config/passwd');

        $this->expectExceptionMessage('symbolic link');
        self::package($root);
    }

    public function test_a_build_missing_what_a_release_needs_is_refused(): void
    {
        $root = Support::releaseTree();
        unlink($root.'/public/build/manifest.json');

        try {
            self::package($root);
            $this->fail('An incomplete build was packaged.');
        } catch (ArchiveError $error) {
            $this->assertStringContainsString('public/build/manifest.json is missing', $error->getMessage());
        }
    }

    public function test_the_release_it_writes_passes_inspection(): void
    {
        $release = self::package(Support::releaseTree());
        $inspection = (new Inspector)->inspect($release->archive, $release->sha256);

        $this->assertSame([], $inspection->problems);
        $this->assertTrue($inspection->passed());
    }

    public function test_policy_scope(): void
    {
        $policy = new PackagePolicy;

        $this->assertTrue($policy->inScope('database'));
        $this->assertTrue($policy->inScope('vendor/laravel/framework/src/x.php'));
        $this->assertFalse($policy->inScope('database/factories/x.php'));
        $this->assertFalse($policy->inScope('vendorish/x.php'));
        $this->assertFalse($policy->inScope('.env'));
        $this->assertNotNull($policy->excluded('vendor/some/pkg/.env.example'));
        $this->assertNull($policy->excluded('bootstrap/cache/services.php'));
    }
}
