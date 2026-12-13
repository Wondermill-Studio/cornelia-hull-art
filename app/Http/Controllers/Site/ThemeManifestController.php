<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Support\Themes;
use Illuminate\Foundation\ViteException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Vite;

/**
 * Serves the stylesheet URL, WOFF2 font CSS and metadata for one registered
 * theme so the public site can switch themes smoothly in place without a full
 * page reload or scroll jump (D-212).
 */
final class ThemeManifestController extends Controller
{
    public function __invoke(string $slug, Themes $themes): JsonResponse
    {
        $theme = $themes->find($slug);

        if ($theme === null) {
            abort(404);
        }

        try {
            $stylesheetUrl = Vite::asset($theme->stylesheet());
        } catch (ViteException) {
            $stylesheetUrl = '';
        }

        $fonts = [];

        foreach ($theme->fontDefinitions() as $definition) {
            try {
                $html = (string) Vite::fonts([$definition['alias']]);
            } catch (ViteException) {
                $html = '';
            }

            $css = preg_match('/<style[^>]*>(.*?)<\/style>/is', $html, $match) === 1
                ? trim($match[1])
                : '';

            $fonts[] = [
                'alias' => $definition['alias'],
                'family' => $definition['family'],
                'css' => $css,
            ];
        }

        return response()
            ->json([
                'slug' => $theme->slug,
                'name' => $theme->name,
                'scheme' => $theme->scheme,
                'background' => $theme->background,
                'assetBase' => $theme->assetUrl(),
                'headline' => $themes->homeHeadline($theme),
                'stylesheetUrl' => $stylesheetUrl,
                'fonts' => $fonts,
            ])
            ->header('Cache-Control', 'no-cache')
            ->header('X-Robots-Tag', 'noindex');
    }
}
