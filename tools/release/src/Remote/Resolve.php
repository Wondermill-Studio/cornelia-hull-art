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
 * The owner's way out of a verdict recovery will not settle on its own
 * (uncertain-database, resume-activation, unknown, a reconcile-activation
 * whose pointer is off the plan, or resume-checks whose checks keep
 * failing). The owner has looked, has done whatever the database needed
 * (a restore, say), and asserts one thing: the database is fit for a
 * release kept on the target, which is to serve.
 *
 * On that assertion, given with the verdict it answers (which must still
 * be the journal's), this starts a new operation whose first record
 * states the assertion in words: that release's settings and caches,
 * writes paused if they were not, the release published and made
 * current, the checks, and writes resumed only if they pass. A journal
 * that cannot be read is first set aside, kept, and a new one begun.
 *
 * It never touches the database: what the owner asserts is theirs.
 */
final class Resolve
{
    public const array VERDICTS = [
        Recovery::UNCERTAIN_DATABASE,
        Recovery::RESUME_ACTIVATION,
        Recovery::UNKNOWN,
        Recovery::RECONCILE_ACTIVATION,
        Recovery::RESUME_CHECKS,
    ];

    /**
     * @param  array<string, mixed>  $params  verdict (the one being resolved), serve (a release name)
     * @param  Closure(string): void  $say
     * @return array<string, mixed>
     */
    public static function run(Target $target, array $params, Closure $say): array
    {
        $verdict = $params['verdict'] ?? null;
        $serve = $params['serve'] ?? null;

        if (! is_string($verdict) || ! is_string($serve)) {
            throw new Refused('Resolving needs the verdict being resolved and the release to serve.');
        }

        if (! in_array($verdict, self::VERDICTS, true)) {
            throw new Refused($verdict.' is not a verdict the owner resolves ('.implode(', ', self::VERDICTS).'); recover --apply settles the others.');
        }

        $layout = $target->layout;
        $lock = Lock::acquire($layout->lock('deploy'), 'resolve '.$verdict);
        $journal = new Journal($layout->journal());

        try {
            $read = $journal->read();
            $assessment = (new Recovery)->assess($read);
            $unreadable = $read['torn'];
        } catch (Throwable $error) {
            $assessment = ['verdict' => Recovery::UNKNOWN, 'operation' => null, 'explanation' => $error->getMessage()];
            $unreadable = true;
        }

        if ($assessment['verdict'] !== $verdict) {
            throw new Refused(sprintf('The journal says %s, not %s: look again (status, recover) before resolving.', $assessment['verdict'], $verdict));
        }

        if (! in_array($serve, $target->releases(), true)) {
            throw new Refused($serve.' is not unpacked on the target.');
        }

        Leftovers::remove($target);
        $target->assertIdentity();
        $expects = Target::migrationNames($target->manifest($serve)->migrations);
        $applied = $target->database()->applied();
        $missing = array_values(array_diff($expects, $applied));
        $ahead = array_values(array_diff($applied, $expects));

        if ($missing !== []) {
            throw new Refused('The database has not run migrations '.$serve.' carries ('.implode(', ', $missing).'): it cannot serve it, whatever is asserted.');
        }

        $activator = new Activator($layout, $target->php);

        try {
            $activator->assertRulesKept();
        } catch (RuntimeException $error) {
            throw new Refused($error->getMessage());
        }

        $activator->prepare($serve);
        $kept = null;

        if ($unreadable && is_file($layout->journal())) {
            $kept = $layout->journal().'.'.gmdate('Ymd\THis\Z').'.unresolved';

            if (! rename($layout->journal(), $kept)) {
                throw new RuntimeException('Could not set the unreadable journal aside.');
            }
        }

        $asserted = sprintf(
            'The owner has looked into %s, whose last operation (%s) was left %s, and asserts that its database is fit for release %s%s, which is to serve. On that assertion the operation is closed%s.',
            $target->name,
            $assessment['operation'] ?? 'unknown',
            $verdict,
            $serve,
            $ahead === [] ? '' : ' although it has run migrations that release does not carry ('.implode(', ', $ahead).')',
            $kept === null ? '' : '; the journal that could not be read is kept as '.basename($kept),
        );

        $pointer = (new Pointer($layout))->read();
        $steps = new Steps($journal, 'resolve '.$verdict.' at '.gmdate('Ymd\THis\Z'), $say);
        $gate = new Gate($layout, $target->php);
        $steps->mark('prepare', Journal::DONE, ['to' => $serve, 'resolves' => $assessment['operation'], 'verdict' => $verdict, 'asserted' => $asserted]);
        ($say)($asserted);

        if (! $layout->gateClosed() && $pointer !== null) {
            $steps->run('gate', function () use ($gate, $pointer) {
                $gate->close($pointer);
                $gate->drain(Deploy::DRAIN_SECONDS);
            });
        }

        $steps->run('activate', function () use ($activator, $serve) {
            $activator->publish($serve);
            $activator->switchTo($serve);
        }, ['to' => $serve]);
        $steps->run('check', fn () => Checks::assertPass($target, $serve));
        $steps->run('reopen', fn () => $layout->gateClosed() ? $gate->open($serve) : null, ['release' => $serve]);
        $lock->release();

        return [
            'summary' => sprintf('Resolved %s: %s serves %s and writes are open.', $verdict, $target->name, $serve),
            'asserted' => $asserted,
            'serve' => $serve,
            'ahead' => $ahead,
            'journal_kept' => $kept === null ? null : basename($kept),
            'operation' => $steps->operation,
        ];
    }
}
