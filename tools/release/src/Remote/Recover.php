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
use Throwable;

/**
 * After an interruption: reads the journal and says what is safe
 * (Release\Operation\Recovery). With apply, it completes only what needs
 * no judgement, and otherwise leaves writes paused:
 *
 * - safe-to-reopen (paused, database untouched): the active release reopens;
 * - resume-checks (switched, not checked): the checks run, and the site
 *   reopens only if they pass;
 * - reconcile-activation (the switch's end unknown): the pointer is read;
 *   if it names the new release the switch happened, and the checks
 *   follow as above; if not, nothing changes;
 * - uncertain-database, resume-activation and unknown: nothing changes.
 *   The owner decides, and says so with resolve (Release\Remote\Resolve).
 *
 * Whatever it completes is journalled under the interrupted operation, so
 * the journal then reads as finished.
 */
final class Recover
{
    /**
     * @param  array<string, mixed>  $params  apply (bool)
     * @param  Closure(string): void  $say
     * @return array<string, mixed>
     */
    public static function run(Target $target, array $params, Closure $say): array
    {
        $layout = $target->layout;
        $journal = new Journal($layout->journal());
        $before = (new Recovery)->assess($journal->read());
        $pointer = (new Pointer($layout))->read();
        $result = ['before' => $before, 'current' => $pointer, 'gate_closed' => $layout->gateClosed(), 'done' => []];

        if (($params['apply'] ?? false) !== true || $before['operation'] === null) {
            return $result + ['summary' => $before['verdict'].': '.$before['explanation']];
        }

        $lock = Lock::acquire($layout->lock('deploy'), 'recover');

        if (($removed = Leftovers::remove($target)) !== []) {
            $result['done'][] = 'Removed what interrupted operations left: '.implode(', ', $removed).'.';
        }

        $steps = new Steps($journal, $before['operation'], $say);
        $gate = new Gate($layout, $target->php);
        $verdict = $before['verdict'];

        if ($verdict === Recovery::RECONCILE_ACTIVATION) {
            $planned = self::planned($journal, $before['operation']);

            if ($pointer !== null && $pointer === $planned) {
                $steps->mark('activate', Journal::DONE, ['recovered' => 'the pointer names the new release']);
                $result['done'][] = 'The switch had happened: the pointer names '.$pointer.'.';
                $verdict = Recovery::RESUME_CHECKS;
            } else {
                $result['done'][] = 'The pointer names '.var_export($pointer, true).', not the new release: nothing changed.';
            }
        }

        if ($verdict === Recovery::RESUME_CHECKS && $pointer !== null) {
            // The settings copied in again and the caches rebuilt first: the
            // operation may have stopped between changing them and that.
            try {
                (new Activator($layout, $target->php))->prepare($pointer);
                $problems = Checks::run($target, $pointer);
            } catch (Throwable $error) {
                $problems = [$error->getMessage()];
            }

            if ($problems === []) {
                $steps->mark('check', Journal::DONE, ['recovered' => true]);
                $result['done'][] = 'The checks passed on '.$pointer.'.';
                $verdict = Recovery::SAFE_TO_REOPEN;
            } else {
                $result['done'][] = "The checks still fail; writes stay paused:\n- ".implode("\n- ", $problems);
            }
        }

        if ($verdict === Recovery::SAFE_TO_REOPEN && $pointer !== null) {
            $steps->run('reopen', fn () => $layout->gateClosed() ? $gate->open($pointer) : null, ['release' => $pointer, 'recovered' => true]);
            $result['done'][] = 'Reopened on '.$pointer.'.';
        }

        $lock->release();
        $after = (new Recovery)->assess($journal->read());

        return $result + ['after' => $after, 'gate_closed_after' => $layout->gateClosed(), 'summary' => $after['verdict'].': '.$after['explanation']];
    }

    /** The release the operation set out to make current, from its prepare record. */
    private static function planned(Journal $journal, string $operation): ?string
    {
        foreach ($journal->read()['records'] as $record) {
            if ($record['operation'] === $operation && $record['step'] === 'prepare' && is_string($record['data']['to'] ?? null)) {
                return $record['data']['to'];
            }
        }

        foreach ($journal->read()['records'] as $record) {
            if ($record['operation'] === $operation && $record['step'] === 'activate' && is_string($record['data']['to'] ?? null)) {
                return $record['data']['to'];
            }
        }

        return null;
    }
}
