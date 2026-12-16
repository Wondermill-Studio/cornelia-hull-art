<?php

namespace App\Support;

use Illuminate\Foundation\Vite;
use Illuminate\Foundation\ViteException;

/**
 * A theme's own CSS as text: its block of tokens and its font faces.
 *
 * Both go into the page itself (resources/views/app.blade.php) and into the
 * answer for a change of look (ThemeManifestController), never as a file of
 * their own. A file can be slow or fail while the rest of the page arrives,
 * and then the theme's painting stood behind another palette's words: dark
 * ink on a night sky, at 2.6:1. As text they come with what names the
 * theme, or the theme does not change at all. A theme's block is about
 * three kilobytes, one compressed.
 */
final class ThemeStyles
{
    public function __construct(private readonly Vite $vite) {}

    /**
     * The theme's tokens: the built stylesheet, or its source where there is
     * no build to read (the development server, a test without one). Empty
     * only when neither can be had.
     */
    public function tokens(Theme $theme): string
    {
        if (! $this->vite->isRunningHot()) {
            try {
                return trim((string) $this->vite->content($theme->stylesheet()));
            } catch (ViteException) {
                // Not built: its source, below.
            }
        }

        $source = base_path($theme->stylesheet());

        return is_file($source) ? trim((string) file_get_contents($source)) : '';
    }

    /**
     * The theme's font faces, one entry for each alias of `@fonts`.
     *
     * @return list<array{alias: string, family: string, css: string}>
     */
    public function fonts(Theme $theme): array
    {
        $fonts = [];

        foreach ($theme->fontDefinitions() as $definition) {
            $fonts[] = [
                'alias' => $definition['alias'],
                'family' => $definition['family'],
                'css' => $this->fontCss($definition['alias']),
            ];
        }

        return $fonts;
    }

    private function fontCss(string $alias): string
    {
        // A copy: what is read here is not this page's to preload, and Vite
        // would name it in the response's Link header.
        $vite = clone $this->vite;

        try {
            $html = (string) $vite->fonts([$alias]);
        } catch (ViteException) {
            return '';
        }

        return preg_match('/<style[^>]*>(.*?)<\/style>/is', $html, $match) === 1 ? trim($match[1]) : '';
    }
}
