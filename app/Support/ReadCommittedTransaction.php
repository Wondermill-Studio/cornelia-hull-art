<?php

namespace App\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The transaction for every change to who may sign in and how: people and
 * their roles (App\Actions\People\PeopleLock), second steps, passkeys,
 * email address, and ending sessions (App\Actions\People\RevokeAccess).
 * Run at READ COMMITTED on MariaDB and MySQL.
 *
 * Why: these transactions read first (the person's roles, the policy's
 * checks, whether she has a second step) and then delete rows that her own
 * requests keep saving, above all her sessions. At the default REPEATABLE
 * READ the first plain read fixes a snapshot, and MariaDB 11.6 and later
 * (innodb_snapshot_isolation, on by default) refuse to delete or lock a row
 * that changed after it: error 1020, "Record has changed since last read".
 * Whoever holds her session had only to keep making requests for an
 * owner's reset or turning her off to fail and leave her signed in. At READ
 * COMMITTED every statement reads what is committed now, so there is no old
 * snapshot to conflict with, on any version of either engine.
 *
 * Nothing these transactions guarantee depends on REPEATABLE READ: each
 * first takes a row lock (the owner role's in PeopleLock, the person's
 * elsewhere), so the changes they guard happen one at a time, and every
 * read after the lock sees the latest committed state. Row locks are the
 * same at both levels; only the locks on gaps between rows go, and no rule
 * here relies on one (the inserts they might have guarded all happen under
 * one of those row locks, or are held by a unique index).
 *
 * The level is set for the next transaction only, and only when this one is
 * the outermost: inside another transaction (the PHP tests' own, or one of
 * these calling another) the outer one's level applies, and MariaDB refuses
 * to change it midway. It is not set when binary logging is on in STATEMENT
 * format, the one setting with which MariaDB and MySQL refuse writes at
 * READ COMMITTED (error 1665, on every write of these transactions); the
 * transaction then runs at the server's own level, as before, and on
 * MariaDB 11.6 or later the failure above can come back.
 *
 * Nor is it set when the binary log's settings cannot be read. Then neither
 * choice is safe for certain, and this one fails less: setting the level on
 * a server that logs in STATEMENT format would make every change to who may
 * sign in fail, every time; not setting it brings back only the failure
 * above, and only while her requests save at the same moment. Either way
 * the level is not READ COMMITTED, and the log says so (a warning, once per
 * process, without the server's details), so it can be put right: binary
 * logging in ROW or MIXED format, or a server whose settings can be read.
 *
 * tests/Feature/Security/RevocationUnderConcurrentSavesTest.php shows the
 * failure and this fix with a second database connection.
 */
final class ReadCommittedTransaction
{
    /** Whether this process has logged that READ COMMITTED was not set. */
    private static bool $warned = false;

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function run(Closure $callback): mixed
    {
        $connection = DB::connection();

        if ($connection->transactionLevel() === 0 && self::canReadCommitted(
            $connection->getDriverName(),
            fn (): ?object => $connection->selectOne('select @@log_bin as log_bin, @@binlog_format as format'),
        )) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return $connection->transaction(fn () => $callback());
    }

    /**
     * Whether READ COMMITTED may be set, given the driver and the server's
     * binary log settings. Public for its tests, which give the settings
     * without a server configured that way.
     *
     * @internal
     *
     * @param  Closure(): (object|null)  $binaryLog  Reads @@log_bin (as log_bin) and @@binlog_format (as format).
     */
    public static function canReadCommitted(string $driver, Closure $binaryLog): bool
    {
        if (! in_array($driver, ['mariadb', 'mysql'], true)) {
            return false;
        }

        try {
            $settings = $binaryLog();
        } catch (QueryException) {
            self::warnOnce('its binary log settings could not be read');

            return false;
        }

        if ((string) ($settings->log_bin ?? '0') === '1' && strtoupper((string) ($settings->format ?? '')) === 'STATEMENT') {
            self::warnOnce('its binary log is in STATEMENT format');

            return false;
        }

        return true;
    }

    private static function warnOnce(string $because): void
    {
        if (self::$warned) {
            return;
        }

        self::$warned = true;

        Log::warning(sprintf(
            'Changes to who may sign in run at the database\'s own isolation level, not READ COMMITTED, because %s. '
            .'On MariaDB 11.6 or later they can then fail while the person\'s own requests save her session '
            .'(App\\Support\\ReadCommittedTransaction).',
            $because,
        ));
    }
}
