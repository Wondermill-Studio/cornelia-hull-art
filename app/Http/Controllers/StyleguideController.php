<?php

namespace App\Http\Controllers;

use App\Site\PublicPage;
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
     * EXPERIMENT (the design audit's AU-42, `D-240`): the home page's
     * featured panel on a phone and a tablet as it is today, beside an
     * arrangement with the picker above the picture, with placeholder
     * pieces of several shapes. For the owner's eye; nothing on the site
     * uses the second arrangement. To be removed, or adopted properly,
     * once he has decided.
     */
    public function featuredComparison(): Response
    {
        abort_if(app()->isProduction(), 404);

        return Inertia::render('site/styleguide-featured');
    }

    /**
     * Sample public pages for the browser tests of page transitions
     * (docs/motion.md, tests/Browser/public-motion.spec.ts): pages in the
     * public layout that do what no real page does yet.
     *
     * - `forgetful`: reads the current page where it should read its own,
     *   and so fails while it is being left.
     * - `own`: reads its own page, and says what it read.
     * - `steps`: one address per step, all of them one page to the
     *   transition (a `group`).
     */
    public function pageMotion(PublicPage $page, string $case): Response
    {
        abort_if(app()->isProduction(), 404);

        return $this->pageMotionSample($page, $case, "The {$case} sample");
    }

    /**
     * One of the three steps of the `steps` sample.
     */
    public function pageMotionStep(PublicPage $page, int $step): Response
    {
        abort_if(app()->isProduction(), 404);

        return $this->pageMotionSample($page, 'steps', "Step {$step} of 3", $step);
    }

    private function pageMotionSample(PublicPage $page, string $case, string $label, ?int $step = null): Response
    {
        return $page->render('site/styleguide-page-motion', 'Page motion sample', null, [
            'sample' => [
                'case' => $case,
                'label' => $label,
                'step' => $step,
                'nextHref' => $step !== null && $step < 3
                    ? route('styleguide.page-motion.step', ['step' => $step + 1], absolute: false)
                    : null,
            ],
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
