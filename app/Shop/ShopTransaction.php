<?php

namespace App\Shop;

use App\Support\ReadCommittedTransaction;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The transaction every change in the shop is made in: placing an order
 * and its holds, applying a payment, closing, ending, raising attention.
 *
 * **One order of locks, everywhere.** Whatever a transaction of the shop
 * locks, it locks in this order, and within each kind in the order of the
 * rows' numbers:
 *
 *     1. the order            (orders, then its checkout's row)
 *     2. pieces               (artworks)
 *     3. print sizes          (print_options)
 *     4. holds                (reservations)
 *     5. the quote            (quotes)
 *
 * A transaction may skip a kind; it never goes back to an earlier one. A
 * new order's own rows are locked by being written and count as taken at
 * the start. The studio's save of a piece locks the piece and then its
 * print sizes (App\Saving), which is the same order. Nothing in the shop
 * changes a hold without first holding the lock of what it is a hold on:
 * the piece's for an original, the print size's for prints. Two
 * transactions that each wait for what the other holds cannot then arise
 * from this code. (They did: see the migration that gave
 * reservations.print_option_id its own index.)
 *
 * **Every read that decides is a locking read**, made after the lock that
 * guards it is held: the piece's row, the print size's row, the sum of
 * what is reserved of a size, an order and its checkout and holds. A
 * locking read sees what is committed now at any isolation level, so the
 * shop sells nothing twice and no print beyond its stock whether or not
 * READ COMMITTED could be set (App\Support\ReadCommittedTransaction says
 * when it cannot). READ COMMITTED is still asked for, because without it
 * MariaDB 11.6 and later refuse a locking read of a row that changed
 * after the transaction's first plain read (error 1020), and the buyer is
 * then told to try again more often than she need be. When it could not
 * be set, the log says so once, in the shop's words. The shop is not
 * closed for it: nothing it guarantees depends on the level.
 *
 * **Giving way is tried again.** A deadlock (1213), a lock waited for too
 * long (1205) and "record has changed since last read" (1020) undo the
 * whole transaction and it is run again from the top, a few times, a
 * moment apart (after a lock wait that ran out, once). What it had written, announcements included, went with
 * it, so nothing is announced for an attempt that was undone. After the
 * last attempt, or inside somebody else's transaction (which cannot be
 * run again from here), it is ShopBusy, and every caller has a "try
 * again" answer for that.
 *
 * After it commits, anything it wrote down to be told (App\Shop\Announcements)
 * is handed to the queue.
 */
final class ShopTransaction
{
    public const ATTEMPTS = 4;

    /** Deadlock; lock wait timeout; record changed since the snapshot. */
    private const GIVING_WAY = [1213, 1205, 1020];

    private static bool $warned = false;

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @return TResult
     */
    public static function run(Closure $change): mixed
    {
        $outermost = DB::transactionLevel() === 0;

        for ($attempt = 1; ; $attempt++) {
            try {
                $result = ReadCommittedTransaction::run($change);

                break;
            } catch (DeadlockException $error) {
                // Laravel's name for the same thing when it happens inside
                // somebody else's transaction, which cannot be run again from here.
                throw new ShopBusy($error);
            } catch (QueryException $error) {
                if (! self::gaveWay($error)) {
                    throw $error;
                }

                // A lock waited for until the database gave up has already
                // cost the server's whole waiting time: once more, no more.
                $most = ($error->errorInfo[1] ?? null) === 1205 ? 2 : self::ATTEMPTS;

                if (! $outermost || $attempt >= $most) {
                    throw new ShopBusy($error);
                }

                usleep(random_int(15, 60) * 1000 * $attempt);
            }
        }

        if ($outermost) {
            self::sayIfNotReadCommitted();
        }

        Announcements::handOver();

        return $result;
    }

    /** Whether an error is the database asking this transaction to give way. */
    public static function gaveWay(QueryException $error): bool
    {
        return in_array($error->errorInfo[1] ?? null, self::GIVING_WAY, true);
    }

    private static function sayIfNotReadCommitted(): void
    {
        $why = ReadCommittedTransaction::whyNot();

        if ($why === null || self::$warned) {
            return;
        }

        self::$warned = true;

        Log::warning(sprintf(
            'The shop\'s checkouts and payments run at the database\'s own isolation level, not READ COMMITTED, because %s. '
            .'Nothing is sold twice for it: every read the shop decides on is made under a lock. But on MariaDB 11.6 or later '
            .'a buyer can be asked to try again while someone else buys the same piece or print size. '
            .'Put it right with binary logging in ROW or MIXED format (App\\Shop\\ShopTransaction).',
            $why,
        ));
    }
}
