<?php

namespace App\Support;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The theme registry (config/site.php) and the choice of active theme.
 */
final class Themes
{
    /** Cookie holding a visitor's chosen public theme slug (unencrypted, same-site). */
    public const COOKIE = 'site_theme';

    public function __construct(
        private readonly Config $config,
        private readonly Application $app,
    ) {}

    /**
     * Every registered theme, keyed by slug, in registry order.
     *
     * @return array<string, Theme>
     */
    public function all(): array
    {
        /** @var array<string, array<string, mixed>> $entries */
        $entries = $this->config->get('site.themes', []);

        $themes = [];

        foreach ($entries as $slug => $entry) {
            $themes[$slug] = Theme::fromConfig($slug, $entry);
        }

        return $themes;
    }

    public function find(string $slug): ?Theme
    {
        return $this->all()[$slug] ?? null;
    }

    /**
     * The theme the site shows to visitors: the one chosen in Site settings,
     * else the one config/site.php names as the default. A slug that is no
     * longer registered (a stale setting) falls through to the default, and
     * that to the first registered theme, so the site never breaks.
     */
    public function active(): Theme
    {
        $chosen = $this->app->make(SiteSettings::class)->theme();

        if (($theme = $this->find($chosen)) !== null) {
            return $theme;
        }

        return $this->defaultTheme();
    }

    /**
     * The theme config/site.php names as the default, or the first one.
     */
    public function defaultTheme(): Theme
    {
        $slug = $this->config->get('site.default_theme');

        if (is_string($slug) && ($theme = $this->find($slug)) !== null) {
            return $theme;
        }

        return $this->first();
    }

    /**
     * The headline for the home page: the one typed in Site settings, else
     * the one that goes with the theme.
     */
    public function homeHeadline(?Theme $theme = null): string
    {
        return $this->app->make(SiteSettings::class)->homeHeadline() ?? ($theme ?? $this->active())->headline;
    }

    /**
     * The theme for this request:
     * 1. Outside production, `?theme=` when it is a registered slug.
     * 2. The visitor's own choice in the `site_theme` cookie, when registered.
     * 3. The default theme chosen in Site settings (falling back to config);
     *    a browser that asks for a dark page then changes it for
     *    darkForRequest() before anything is drawn.
     */
    public function forRequest(Request $request): Theme
    {
        return $this->chosenFor($request) ?? $this->active();
    }

    /**
     * The theme a visitor who has chosen none is given when their browser
     * asks for dark pages: the one named in Site settings (falling back to
     * config). Null when there is nothing to decide: they have chosen, or
     * the site shows everyone the same look.
     *
     * Which of the two it is, only the browser knows (a request does not
     * say), so the page carries both and a line of script in its head
     * chooses (resources/views/app.blade.php). It is not a choice of the
     * visitor's, so nothing is remembered of it.
     */
    public function darkForRequest(Request $request): ?Theme
    {
        if ($this->chosenFor($request) !== null) {
            return null;
        }

        $dark = $this->dark();

        return $dark === null || $dark->slug === $this->active()->slug ? null : $dark;
    }

    /**
     * The look for visitors whose browser asks for dark pages, or null when
     * they see what everyone sees.
     */
    public function dark(): ?Theme
    {
        $slug = $this->app->make(SiteSettings::class)->darkTheme();

        return $slug === null ? null : ($this->darkOnes()[$slug] ?? null);
    }

    /**
     * The registered themes that are dark: the only ones that can be shown
     * to a browser that asks for dark pages.
     *
     * @return array<string, Theme>
     */
    public function darkOnes(): array
    {
        return array_filter($this->all(), fn (Theme $theme): bool => $theme->scheme === 'dark');
    }

    /**
     * What this request itself asks for: a preview, or the visitor's own
     * choice. Null when it asks for nothing registered.
     */
    private function chosenFor(Request $request): ?Theme
    {
        $preview = $request->query('theme');

        if (is_string($preview) && ! $this->app->isProduction() && ($theme = $this->find($preview)) !== null) {
            return $theme;
        }

        $chosen = $request->cookie(self::COOKIE);

        return is_string($chosen) ? $this->find($chosen) : null;
    }

    /**
     * Every registered theme in registry order, shaped for the public theme picker.
     *
     * @return list<array{slug: string, name: string, scheme: 'light'|'dark', swatch: string}>
     */
    public function pickerOptions(): array
    {
        return array_values(array_map(
            static fn (Theme $theme): array => $theme->toPickerOption(),
            $this->all(),
        ));
    }

    private function first(): Theme
    {
        $themes = $this->all();

        if ($themes === []) {
            throw new RuntimeException('No themes are registered in config/site.php.');
        }

        return reset($themes);
    }
}
