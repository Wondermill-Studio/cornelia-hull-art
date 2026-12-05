<?php

namespace App\Http\Controllers;

use App\Support\Theme;
use App\Support\Themes;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A review page for the themes and the shared UI kit. Not served in
 * production.
 */
class StyleguideController extends Controller
{
    public function __invoke(Themes $themes): Response
    {
        abort_if(app()->isProduction(), 404);

        return Inertia::render('site/styleguide', [
            'themes' => array_values(array_map(fn (Theme $theme): array => [
                'slug' => $theme->slug,
                'name' => $theme->name,
                'scheme' => $theme->scheme,
                'description' => $theme->description,
            ], $themes->all())),
        ]);
    }
}
