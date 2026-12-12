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

    /**
     * The faults site:check-target necessarily finds in a database with no
     * table yet (its exact words, app/Console/Commands/CheckTarget.php and
     * App\Support\MailReadiness). Before an installation migrates, these
     * and only these are let through: any other fault is a setting to fix
     * first. Should the application's wording change, the check fails
     * closed (the installation is refused before migrating) until these
     * are updated.
     */
    public const array EMPTY_DATABASE_FAULTS = [
        'Database: it cannot be read, or it has no settings table yet.',
        'Mail: Site settings could not be read (is the database reachable?), so the contact email was not checked.',
    ];

    /**
     * site:check-target before an installation migrates anything: refuses
     * on any fault an empty, unmarked database does not explain.
     */
    public static function assertReadyToMigrate(Target $target, string $release): void
    {
        $result = $target->php->run($target->layout, $release, ['site:check-target', '--json']);

        if ($result['exit'] === 0) {
            return;
        }

        $report = self::report($result['output']);

        if ($report === null) {
            throw new Refused("site:check-target failed and gave no readable report; nothing was migrated:\n".mb_substr(trim($result['errors']."\n".$result['output']), 0, 1500));
        }

        $faults = array_values(array_diff($report, self::EMPTY_DATABASE_FAULTS));

        if ($faults !== []) {
            throw new Refused("The settings have faults; nothing was migrated and nothing is served. Fix them and install again:\n- ".implode("\n- ", $faults));
        }
    }

    /** @return list<string>|null the faults of site:check-target --json, or null when its output holds no report */
    private static function report(string $output): ?array
    {
        $start = strpos($output, '{');

        while ($start !== false) {
            $decoded = json_decode(substr($output, $start), true);

            if (is_array($decoded) && is_array($decoded['faults'] ?? null)) {
                return array_values(array_map(fn (mixed $fault) => is_scalar($fault) ? (string) $fault : '', $decoded['faults']));
            }

            $start = strpos($output, "\n{", $start + 1);
            $start = $start === false ? false : $start + 1;
        }

        return null;
    }

    public static function assertPass(Target $target, string $release): void
    {
        $problems = self::run($target, $release);

        if ($problems !== []) {
            throw new RuntimeException("The checks did not pass:\n- ".implode("\n- ", $problems));
        }
    }
}
