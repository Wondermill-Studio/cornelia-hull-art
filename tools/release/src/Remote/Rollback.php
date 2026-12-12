<?php

declare(strict_types=1);

namespace Release\Remote;

use Closure;
use Release\Host\Activator;
use Release\Host\Gate;
use Release\Host\Pointer;
use Release\Operation\Journal;
use Release\Operation\Lock;
use RuntimeException;

/**
 * Back to a release still unpacked on the target, by code alone: allowed
 * only when the database already holds everything that release expects,
 * and every migration run since was reviewed as leaving the database
 * usable by the release before it (the rollback class compatible, read
 * from the plans kept with each deploy). Otherwise going back needs a
 * reviewed forward fix or, by the owner's decision, a restore: refused.
 *
 * The gate closes for the switch, as for a deploy, so the journal reads
 * the same way and a failed check leaves it closed.
 */
final class Rollback
{
    /**
     * @param  array<string, mixed>  $params  to (a release name)
     * @param  Closure(string): void  $say
     * @return array<string, mixed>
     */
    public static function run(Target $target, array $params, Closure $say): array
    {
        $to = $params['to'] ?? null;

        if (! is_string($to)) {
            throw new Refused('Say which release to go back to.');
        }

        $layout = $target->layout;
        $lock = Lock::acquire($layout->lock('deploy'), 'rollback to '.$to);
        $journal = new Journal($layout->journal());
        Steps::assertSettled($journal);
        $from = (new Pointer($layout))->read();

        if ($from === null || $layout->gateClosed()) {
            throw new Refused('The target has no open, active release to go back from.');
        }

        if ($to === $from || ! in_array($to, $target->releases(), true)) {
            throw new Refused($to === $from ? $to.' is already the active release.' : $to.' is not unpacked on the target.');
        }

        self::assertCompatible($target, $to);
        $steps = new Steps($journal, 'rollback to '.$to.' at '.gmdate('Ymd\THis\Z'), $say);
        $gate = new Gate($layout, $target->php);
        $activator = new Activator($layout, $target->php);

        $steps->run('prepare', fn () => $activator->prepare($to), ['from' => $from, 'to' => $to]);
        $steps->run('gate', function () use ($gate, $from) {
            $gate->close($from);
            $gate->drain(Deploy::DRAIN_SECONDS);
        });
        $steps->run('activate', function () use ($activator, $to) {
            $activator->publish($to);
            $activator->switchTo($to);
        });
        $steps->run('check', fn () => Checks::assertPass($target, $to));
        $steps->run('reopen', fn () => $gate->open($to), ['release' => $to]);
        $lock->release();

        return ['summary' => sprintf('%s is back on %s (was %s).', $target->name, $to, $from), 'from' => $from, 'to' => $to, 'operation' => $steps->operation];
    }

    private static function assertCompatible(Target $target, string $to): void
    {
        $expects = Target::migrationNames($target->manifest($to)->migrations);
        $applied = $target->database()->applied();
        $missing = array_diff($expects, $applied);

        if ($missing !== []) {
            throw new Refused('The database has not run migrations '.$to.' carries: '.implode(', ', $missing).'.');
        }

        $reviewed = [];

        foreach (glob($target->layout->root.'/shared/deploys/*.plan.json') ?: [] as $file) {
            $plan = json_decode((string) file_get_contents($file), true);

            foreach (is_array($plan) && is_array($plan['added_migrations'] ?? null) ? $plan['added_migrations'] : [] as $migration) {
                if (is_array($migration) && is_string($migration['path'] ?? null)) {
                    $name = basename($migration['path'], '.php');
                    // Any plan that reviewed it as not compatible wins.
                    $reviewed[$name] = ($reviewed[$name] ?? true) && ($migration['review'] ?? null) === 'compatible';
                }
            }
        }

        $blocking = array_values(array_filter(array_diff($applied, $expects), fn (string $name) => ($reviewed[$name] ?? false) !== true));

        if ($blocking !== []) {
            throw new Refused('Going back to '.$to.' by code alone is not safe: these migrations ran since and are not reviewed as compatible with it: '
                .implode(', ', $blocking).'. Going back needs a reviewed forward fix or a restore (the owner\'s decision).');
        }

        if (! is_file($target->layout->env())) {
            throw new RuntimeException('The target has no settings.');
        }
    }
}
