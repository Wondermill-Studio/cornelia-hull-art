<?php

namespace App\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One public-site theme from the registry in config/site.php.
 *
 * Its colours, fonts and shapes live in resources/css/themes/{slug}.css and
 * its scenery in public/themes/{slug}/; this class only carries what the
 * server needs to pick and load them.
 *
 * @phpstan-type FontStyles array{normal?: list<int>, italic?: list<int>}
 * @phpstan-type FontDefinition array{family: string, alias: string, weights: list<int>, styles: list<'normal'|'italic'>, preload: bool}
 */
final readonly class Theme
{
    /**
     * @param  'light'|'dark'  $scheme
     * @param  array<string, FontStyles>  $fonts  Family name => weights per style.
     * @param  string  $headline  The home page headline that goes with the theme.
     * @param  string  $swatch  The dot colour shown in the public footer theme picker.
     */
    public function __construct(
        public string $slug,
        public string $name,
        public string $scheme,
        public string $background,
        public string $description,
        public array $fonts = [],
        public string $headline = '',
        public string $swatch = '',
    ) {}

    /**
     * Build a theme from its registry entry.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function fromConfig(string $slug, array $entry): self
    {
        $scheme = $entry['scheme'] ?? 'light';

        if (! in_array($scheme, ['light', 'dark'], true)) {
            throw new InvalidArgumentException("Theme [{$slug}] has an unknown scheme; use light or dark.");
        }

        /** @var array<string, FontStyles> $fonts */
        $fonts = $entry['fonts'] ?? [];

        $background = (string) ($entry['background'] ?? '');

        return new self(
            slug: $slug,
            name: (string) ($entry['name'] ?? $slug),
            scheme: $scheme,
            background: $background,
            description: (string) ($entry['description'] ?? ''),
            fonts: $fonts,
            headline: (string) ($entry['headline'] ?? ''),
            swatch: (string) ($entry['swatch'] ?? $background),
        );
    }

    /**
     * The theme's typefaces in words, "Lora and Mulish": for the
     * styleguide, not for the studio, where a look is described by its
     * colours and scenery alone.
     */
    public function typefaces(): string
    {
        $families = array_keys($this->fonts);
        $last = array_pop($families);

        return $families === [] ? (string) $last : implode(', ', $families).' and '.$last;
    }

    public function isDark(): bool
    {
        return $this->scheme === 'dark';
    }

    /**
     * The theme's scheme as the page declares it: "only light" or "only
     * dark". Each theme has its one palette, painted to go with its scenery.
     * Without "only", a browser that darkens pages by itself recolours the
     * words and leaves the painting, and the hero's words wash out. Each
     * theme's stylesheet says the same.
     */
    public function colorScheme(): string
    {
        return "only {$this->scheme}";
    }

    /**
     * Public URL of the theme's scenery folder, or of a file inside it.
     */
    public function assetUrl(string $path = ''): string
    {
        return asset(rtrim("themes/{$this->slug}/{$path}", '/'));
    }

    /**
     * Vite entry for the theme's stylesheet.
     */
    public function stylesheet(): string
    {
        return "resources/css/themes/{$this->slug}.css";
    }

    /**
     * Font families in the shape the Laravel Vite plugin's bunny() helper
     * takes. A family whose italic weights differ from its upright ones is
     * split in two, so only the faces the theme uses are downloaded.
     *
     * @return list<FontDefinition>
     */
    public function fontDefinitions(): array
    {
        $definitions = [];

        foreach ($this->fonts as $family => $styles) {
            $alias = Str::slug($family);
            $normal = $styles['normal'] ?? [];
            $italic = $styles['italic'] ?? [];

            if ($normal !== [] && $normal === $italic) {
                $definitions[] = ['family' => $family, 'alias' => $alias, 'weights' => $normal, 'styles' => ['normal', 'italic'], 'preload' => true];

                continue;
            }

            if ($normal !== []) {
                $definitions[] = ['family' => $family, 'alias' => $alias, 'weights' => $normal, 'styles' => ['normal'], 'preload' => true];
            }

            if ($italic !== []) {
                $definitions[] = ['family' => $family, 'alias' => "{$alias}-italic", 'weights' => $italic, 'styles' => ['italic'], 'preload' => false];
            }
        }

        return $definitions;
    }

    /**
     * Aliases for the `@fonts` Blade directive.
     *
     * @return list<string>
     */
    public function fontAliases(): array
    {
        return array_column($this->fontDefinitions(), 'alias');
    }

    /**
     * What the front end needs, shared with every Inertia page.
     *
     * @return array{slug: string, name: string, scheme: 'light'|'dark', assetBase: string}
     */
    public function toInertia(): array
    {
        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'scheme' => $this->scheme,
            'assetBase' => $this->assetUrl(),
        ];
    }

    /**
     * What the public theme picker needs for each registered theme.
     *
     * @return array{slug: string, name: string, scheme: 'light'|'dark', swatch: string}
     */
    public function toPickerOption(): array
    {
        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'scheme' => $this->scheme,
            'swatch' => $this->swatch,
        ];
    }
}
