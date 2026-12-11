<?php

namespace App\Site;

use App\Support\Theme;

/**
 * The theme's hero painting as something the first response can ask the
 * browser to fetch early (the design audit's AU-32).
 *
 * The painting is the largest thing drawn on the pages that open with it,
 * and it is drawn by the page's scripts: where pages are not rendered on
 * the server (the host has no Node), the browser would otherwise learn of
 * the file only once the last script had run. One `preload` link in the
 * head (resources/views/app.blade.php) lets it start with the stylesheets.
 * Where pages are rendered on the server (the development site), the
 * picture is in the response and React writes the link itself, so the
 * template adds none.
 *
 * Only the pages that open on the painting are named, so nothing is
 * fetched that a page does not draw; the footer's painting, far down the
 * page, is never preloaded. The address is the one the page itself uses
 * (`theme.assetBase` + `/hero.webp`, resources/js/components/site/scenery-image.tsx),
 * so the picture is fetched once. A browser test holds the two lists
 * together: a page has the link exactly when it draws the hero
 * (tests/Browser/site-scenery-preload.spec.ts).
 */
final class HeroScenery
{
    /** The file every theme paints its hero on (docs/theming.md). */
    public const FILE = 'hero.webp';

    /**
     * The pages (by Inertia component) that open on the hero painting:
     * the home page (SceneryHero) and the exhibition pages
     * (ExhibitionPage), and the home page's layout sample.
     *
     * @var list<string>
     */
    public const PAGES = [
        'site/home',
        'site/gallery',
        'site/made-to-order',
        'site/styleguide-home',
    ];

    /**
     * The address to preload for this page in this theme, or null when
     * the page does not open on the painting (or has no theme: the
     * studio).
     */
    public static function preload(?Theme $theme, mixed $component): ?string
    {
        if ($theme === null || ! is_string($component) || ! in_array($component, self::PAGES, true)) {
            return null;
        }

        return $theme->assetUrl(self::FILE);
    }
}
