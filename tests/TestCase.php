<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to run against anything but a dedicated test database, since
     * tests wipe the database they use.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Tests must use a database ending in \"_test\"; got \"{$database}\".");
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * Matches a theme's stylesheet link in rendered HTML, whether Vite's dev
     * server is serving the source file or the page uses the compiled build
     * (as in CI), where the file name carries a hash.
     */
    protected function themeStylesheetPattern(string $slug = '[a-z0-9-]+'): string
    {
        return '#<link[^>]+href="[^"]*(?:resources/css/themes/'.$slug.'\.css|/build/assets/'.$slug.'-[\w-]+\.css)"#';
    }
}
