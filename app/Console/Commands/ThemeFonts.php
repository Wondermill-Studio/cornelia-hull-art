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
        /** @var array<string, array{family: string, alias: string, weights: list<int>, styles: list<'normal'|'italic'>, preload: bool}> $definitions */
        $definitions = [];

        foreach ($themes->all() as $theme) {
            foreach ($theme->fontDefinitions() as $definition) {
                $alias = $definition['alias'];

                if (! isset($definitions[$alias])) {
                    $definitions[$alias] = $definition;

                    continue;
                }

                $weights = array_values(array_unique([...$definitions[$alias]['weights'], ...$definition['weights']]));
                sort($weights);

                $styles = array_values(array_unique([...$definitions[$alias]['styles'], ...$definition['styles']]));

                $definitions[$alias]['weights'] = $weights;
                $definitions[$alias]['styles'] = $styles;
                $definitions[$alias]['preload'] = $definitions[$alias]['preload'] || $definition['preload'];
            }
        }

        $this->line((string) json_encode(array_values($definitions), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
