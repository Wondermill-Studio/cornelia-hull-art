<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Vite;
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

        // While Vite's dev server runs, public/hot makes every page ask it
        // for assets, and CI, which has only the build, sees other pages.
        // Where there is a build, use it, as CI does.
        if (is_file(public_path('build/manifest.json'))) {
            Vite::useHotFile(storage_path('framework/testing/no-hot-file'));
        }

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
     * Matches a theme's own colours in rendered HTML: they are in the page
     * itself (App\Support\ThemeStyles), and the block has to have come with
     * something in it.
     */
    protected function themeStylesheetPattern(string $slug = '[a-z0-9-]+'): string
    {
        return '#<style data-site-theme-css="'.$slug.'">[^<]*--background:#';
    }
}
