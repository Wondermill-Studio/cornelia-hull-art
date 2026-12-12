<?php

declare(strict_types=1);

namespace Release\Operation;

/**
 * Reads the journal after an interruption and says what is safe, failing
 * closed (deployment-tool.md, "Journal completed phases").
 *
 * A deploy's steps, in order: prepare (checks and unpacking; changes
 * nothing the site uses), gate (writes paused), backup, migrate, activate
 * (the new release made current), check, reopen. Recovery never reopens
 * a database it is unsure of, and never decides on a restore: that stays
 * the owner's.
 */
final class Recovery
{
    /** The last operation finished, or nothing was ever started. */
    public const string CLEAN = 'clean';

    /** Stopped before writes were paused: nothing the site uses changed. */
    public const string NOTHING_CHANGED = 'nothing-changed';

    /** Writes paused, the database untouched: the serving release may reopen. */
    public const string SAFE_TO_REOPEN = 'safe-to-reopen';

    /** Activated but not checked: run the checks, then reopen. */
    public const string RESUME_CHECKS = 'resume-checks';

    /** Activation began and its end is unknown: read which release is current before anything else. */
    public const string RECONCILE_ACTIVATION = 'reconcile-activation';

    /** Migrations finished; the new release was not made current. Stay paused; continue the deploy. */
    public const string RESUME_ACTIVATION = 'resume-activation';

    /** A migration began and its outcome is unknown or it failed: stay paused; the owner decides. */
    public const string UNCERTAIN_DATABASE = 'uncertain-database';

    /** The journal itself cannot be trusted: stay paused; the owner decides. */
    public const string UNKNOWN = 'unknown';

    public const array STEPS = ['prepare', 'gate', 'backup', 'migrate', 'activate', 'check', 'reopen'];

    /**
     * @param  array{records: list<array{at: string, operation: string, step: string, state: string, data: array<string, mixed>}>, torn: bool}  $journal
     * @return array{verdict: string, operation: string|null, explanation: string}
     */
    public function assess(array $journal): array
    {
        $records = $journal['records'];

        if ($journal['torn']) {
            return self::verdict(self::UNKNOWN, $records === [] ? null : end($records)['operation'], 'The journal ends in a record cut short: what the last step did is not known. Writes stay paused until it is looked into.');
        }

        if ($records === []) {
            return self::verdict(self::CLEAN, null, 'No operation has been recorded.');
        }

        $operation = end($records)['operation'];
        $state = [];

        foreach ($records as $record) {
            if ($record['operation'] === $operation) {
                $state[$record['step']] = $record['state'];
            }
        }

        foreach (array_keys($state) as $step) {
            if (! in_array($step, self::STEPS, true)) {
                return self::verdict(self::UNKNOWN, $operation, 'The journal names a step "'.$step.'" this tool does not know.');
            }
        }

        $done = fn (string $step): bool => ($state[$step] ?? null) === Journal::DONE;
        $begun = fn (string $step): bool => isset($state[$step]);

        return match (true) {
            $done('reopen') => self::verdict(self::CLEAN, $operation, 'The last operation finished and the site was reopened.'),
            $begun('migrate') && ! $done('migrate') => self::verdict(self::UNCERTAIN_DATABASE, $operation, ($state['migrate'] === Journal::FAILED ? 'A migration failed' : 'A migration began and its outcome is not known').'. MariaDB commits table changes as it goes, so the database may be part-way. Writes stay paused; the owner decides between a reviewed forward fix and a restore.'),
            $begun('activate') && ! $done('activate') => self::verdict(self::RECONCILE_ACTIVATION, $operation, 'The switch to the new release began and its end is not known. Read which release is current, and compare it with the plan, before anything else.'),
            $done('migrate') && ! $begun('activate') => self::verdict(self::RESUME_ACTIVATION, $operation, 'The migrations finished but the new release was not made current: the database is ahead of the release serving it. Writes stay paused. Continue the deploy, or reopen the old release only if the plan\'s rollback class is none or compatible.'),
            $done('activate') => self::verdict(self::RESUME_CHECKS, $operation, 'The new release is current but was not checked. Run the checks; reopen only if they pass.'),
            $begun('gate') && ! $begun('migrate') => self::verdict(self::SAFE_TO_REOPEN, $operation, 'Writes were paused and the database was not touched'.($begun('backup') && ! $done('backup') ? ' (the backup did not finish and is not to be relied on)' : '').'. The release still current may reopen.'),
            default => self::verdict(self::NOTHING_CHANGED, $operation, 'The operation stopped before writes were paused: nothing the site uses was changed.'),
        };
    }

    /** @return array{verdict: string, operation: string|null, explanation: string} */
    private static function verdict(string $verdict, ?string $operation, string $explanation): array
    {
        return ['verdict' => $verdict, 'operation' => $operation, 'explanation' => $explanation];
    }
}
