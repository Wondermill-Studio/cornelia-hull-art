<?php

declare(strict_types=1);

namespace Release\Remote;

use RuntimeException;
use Throwable;

/**
 * What must hold before a release is reopened to visitors: the
 * application's own target check (site:check-target: the settings, the
 * database's mark, the mail and Stripe rules for this target), every
 * migration the release carries recorded as run, and Laravel's caches
 * built for it.
 */
final class Checks
{
    /** @return list<string> the problems; none means the release may serve */
    public static function run(Target $target, string $release): array
    {
        $problems = [];

        try {
            $target->php->artisan($target->layout, $release, ['site:check-target']);
        } catch (RuntimeException $error) {
            $problems[] = 'site:check-target: '.$error->getMessage();
        }

        try {
            $pending = array_values(array_diff(
                Target::migrationNames($target->manifest($release)->migrations),
                $target->database()->applied(),
            ));

            if ($pending !== []) {
                $problems[] = 'Migrations not run: '.implode(', ', $pending);
            }
        } catch (Throwable $error) {
            $problems[] = 'The migration ledger: '.$error->getMessage();
        }

        if (! is_file($target->layout->release($release).'/bootstrap/cache/config.php')) {
            $problems[] = 'The release\'s configuration cache was not built.';
        }

        return $problems;
    }

    public static function assertPass(Target $target, string $release): void
    {
        $problems = self::run($target, $release);

        if ($problems !== []) {
            throw new RuntimeException("The checks did not pass:\n- ".implode("\n- ", $problems));
        }
    }
}
