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
     * The theme the site shows to visitors.
     *
     * The slug comes from config for now; when site settings arrive this is
     * the one place to read the stored choice instead. An unknown slug falls
     * back to the first registered theme so a stale setting never breaks the
     * site.
     */
    public function active(): Theme
    {
        $slug = $this->config->get('site.default_theme');

        if (is_string($slug) && ($theme = $this->find($slug)) !== null) {
            return $theme;
        }

        return $this->first();
    }

    /**
     * The theme for this request: the active one, or outside production the
     * one named by `?theme=` when it is a registered slug.
     */
    public function forRequest(Request $request): Theme
    {
        $preview = $request->query('theme');

        if (is_string($preview) && ! $this->app->isProduction() && ($theme = $this->find($preview)) !== null) {
            return $theme;
        }

        return $this->active();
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
