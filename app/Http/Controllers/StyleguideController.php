<?php

namespace App\Http\Controllers;

use App\Support\Theme;
use App\Support\Themes;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Review pages for the themes and the shared UI kit. Not served in
 * production.
 */
class StyleguideController extends Controller
{
    /**
     * Every token and shared component in the active theme.
     */
    public function index(Themes $themes): Response
    {
        abort_if(app()->isProduction(), 404);

        return Inertia::render('site/styleguide', [
            'themes' => $this->themeOptions($themes),
        ]);
    }

    /**
     * The home page layout assembled from the public components, with
     * placeholder content.
     */
    public function home(Themes $themes): Response
    {
        abort_if(app()->isProduction(), 404);

        return Inertia::render('site/styleguide-home', [
            'themes' => $this->themeOptions($themes),
        ]);
    }

    /**
     * The registered themes, for the theme switcher.
     *
     * @return list<array{slug: string, name: string, scheme: 'light'|'dark', description: string}>
     */
    private function themeOptions(Themes $themes): array
    {
        return array_values(array_map(fn (Theme $theme): array => [
            'slug' => $theme->slug,
            'name' => $theme->name,
            'scheme' => $theme->scheme,
            'description' => $theme->description,
        ], $themes->all()));
    }
}
