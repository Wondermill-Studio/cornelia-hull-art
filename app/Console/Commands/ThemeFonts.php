<?php

namespace App\Console\Commands;

use App\Support\Themes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints the fonts every theme needs as JSON. vite.config.ts reads this so
 * the theme registry stays the only place a theme's fonts are listed.
 */
#[Signature('theme:fonts')]
#[Description('List the font families all themes use, as JSON for vite.config.ts')]
class ThemeFonts extends Command
{
    public function handle(Themes $themes): int
    {
        $definitions = [];

        foreach ($themes->all() as $theme) {
            foreach ($theme->fontDefinitions() as $definition) {
                $definitions[$definition['alias']] = $definition;
            }
        }

        $this->line((string) json_encode(array_values($definitions), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
