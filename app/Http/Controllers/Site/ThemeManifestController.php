<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Support\Themes;
use App\Support\ThemeStyles;
use Illuminate\Http\JsonResponse;

/**
 * Serves the tokens, WOFF2 font CSS and metadata for one registered theme so
 * the public site can switch themes smoothly in place without a full page
 * reload or scroll jump (D-212). The tokens come as text in the one answer,
 * so a look arrives whole or not at all (App\Support\ThemeStyles).
 */
final class ThemeManifestController extends Controller
{
    public function __invoke(string $slug, Themes $themes, ThemeStyles $styles): JsonResponse
    {
        $theme = $themes->find($slug);

        if ($theme === null) {
            abort(404);
        }

        return response()
            ->json([
                'slug' => $theme->slug,
                'name' => $theme->name,
                'scheme' => $theme->scheme,
                'background' => $theme->background,
                'assetBase' => $theme->assetUrl(),
                'headline' => $themes->homeHeadline($theme),
                'css' => $styles->tokens($theme),
                'fonts' => $styles->fonts($theme),
            ])
            ->header('Cache-Control', 'no-cache')
            ->header('X-Robots-Tag', 'noindex');
    }
}
