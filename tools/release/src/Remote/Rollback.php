<?php

declare(strict_types=1);

namespace Release\Remote;

use Closure;
use Release\Host\Activator;
use Release\Host\Gate;
use Release\Host\Pointer;
use Release\Operation\Journal;
use Release\Operation\Lock;
use Release\Operation\Recovery;
use RuntimeException;
use Throwable;

/**
 * Back to a release still unpacked on the target, by code alone: allowed
 * only when the database already holds everything that release expects,
 * and every migration run since was reviewed as leaving the database
 * usable by the release before it (the rollback class compatible, read
 * from the plans kept with each deploy). Otherwise going back needs a
 * reviewed forward fix or, by the owner's decision, a restore: refused.
 *
 * The gate closes for the switch, as for a deploy, so the journal reads
 * the same way and a failed check leaves it closed. It is also the way
 * out when a deploy switched and its checks keep failing (recovery says
 * resume-checks): from there it goes back with the gate still closed.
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
        $from = (new Pointer($layout))->read();
        $afterFailedChecks = self::afterFailedChecks($journal, $from);

        if (! $afterFailedChecks) {
            Steps::assertSettled($journal);

            if ($from === null || $layout->gateClosed()) {
                throw new Refused('The target has no open, active release to go back from.');
            }
        }

        if ($from === null || $to === $from || ! in_array($to, $target->releases(), true)) {
            throw new Refused($to === $from ? $to.' is already the active release.' : $to.' is not unpacked on the target.');
        }

        Leftovers::remove($target);
        $target->assertIdentity();
        self::assertCompatible($target, $to);
        $activator = new Activator($layout, $target->php);

        try {
            $activator->assertRulesKept();
        } catch (RuntimeException $error) {
            throw new Refused($error->getMessage());
        }

        $steps = new Steps($journal, 'rollback to '.$to.' at '.gmdate('Ymd\THis\Z'), $say);
        $gate = new Gate($layout, $target->php);

        $steps->run('prepare', fn () => $activator->prepare($to), ['from' => $from, 'to' => $to]);
        $steps->run('gate', function () use ($gate, $from, $layout) {
            if (! $layout->gateClosed()) {
                $gate->close($from);
            }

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

    /**
     * A deploy (or rollback) switched to the active release and its checks
     * have not passed (recovery says resume-checks): the gate is closed and
     * going back to a release before is allowed from there.
     */
    private static function afterFailedChecks(Journal $journal, ?string $current): bool
    {
        try {
            $assessment = (new Recovery)->assess($journal->read());
        } catch (Throwable) {
            return false;
        }

        return $assessment['verdict'] === Recovery::RESUME_CHECKS && $current !== null;
    }

    /**
     * Going back by code alone is safe only when the database already holds
     * every migration the release expects, and each migration run since was
     * reviewed as compatible with that very release: a review vouches only
     * for the release its deploy started from (the plan's from), so going
     * back past more than one deploy that migrated is refused.
     */
    private static function assertCompatible(Target $target, string $to): void
    {
        $expects = Target::migrationNames($target->manifest($to)->migrations);
        $applied = $target->database()->applied();
        $missing = array_diff($expects, $applied);

        if ($missing !== []) {
            throw new Refused('The database has not run migrations '.$to.' carries: '.implode(', ', $missing).'.');
        }

        /** @var array<string, list<array{from: string|null, compatible: bool}>> $reviewed */
        $reviewed = [];

        foreach (glob($target->layout->root.'/shared/deploys/*.plan.json') ?: [] as $file) {
            $plan = json_decode((string) file_get_contents($file), true);
            $from = is_array($plan) && is_array($plan['from'] ?? null) && is_string($plan['from']['release'] ?? null) ? $plan['from']['release'] : null;

            foreach (is_array($plan) && is_array($plan['added_migrations'] ?? null) ? $plan['added_migrations'] : [] as $migration) {
                if (is_array($migration) && is_string($migration['path'] ?? null)) {
                    $reviewed[basename($migration['path'], '.php')][] = ['from' => $from, 'compatible' => ($migration['review'] ?? null) === 'compatible'];
                }
            }
        }

        $unreviewed = [];
        $beyond = [];

        foreach (array_diff($applied, $expects) as $name) {
            $reviews = $reviewed[$name] ?? [];

            if ($reviews === [] || in_array(false, array_column($reviews, 'compatible'), true)) {
                // Any plan that reviewed it as not compatible wins.
                $unreviewed[] = $name;
            } elseif (! in_array($to, array_column($reviews, 'from'), true)) {
                $beyond[] = $name;
            }
        }

        if ($unreviewed !== []) {
            throw new Refused('Going back to '.$to.' by code alone is not safe: these migrations ran since and are not reviewed as compatible with it: '
                .implode(', ', $unreviewed).'. Going back needs a reviewed forward fix or a restore (the owner\'s decision).');
        }

        if ($beyond !== []) {
            throw new Refused('Going back to '.$to.' by code alone is not safe: these migrations were reviewed as compatible with a later release, not with '.$to.': '
                .implode(', ', $beyond).'. Go back one release at a time only where each step was reviewed, or decide on a restore.');
        }

        if (! is_file($target->layout->env())) {
            throw new RuntimeException('The target has no settings.');
        }
    }
}
