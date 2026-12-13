<?php

namespace App\Shop;

use App\Enums\ReservationState;
use App\Models\PrintOption;
use App\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * How many prints of one size can still be had (plan section 5, D-169).
 *
 * The recorded stock is never counted down. What is free is the recorded
 * stock less what is held or taken, so a reservation that is released
 * gives its prints back simply by no longer counting. A size with no
 * recorded stock is unlimited.
 *
 * The answer is only worth acting on under a lock: free() first locks the
 * print size's row until the transaction ends, and whoever reserves does
 * so in that same transaction, so two buyers of the last print are taken
 * one at a time and the second is told it has just sold out.
 *
 * And it is only right if it is read after that lock is held, as things
 * are then, not as they were when the transaction began: at REPEATABLE
 * READ a plain read answers from a snapshot that can be older than the
 * wait for the lock, and every buyer who waited would see the stock as it
 * was and be let in. So the count that decides (reservedUnderLock()) is a
 * locking read, which reads what is committed now at every isolation
 * level. Everything that changes a hold of a print size holds that size's
 * lock while it does (App\Shop\ShopTransaction), so the rows it reads
 * are not being changed by anyone.
 */
final class PrintStock
{
    /**
     * The print size, locked, and how many are free: null for unlimited,
     * never less than zero. Null altogether if there is no such print size.
     *
     * @return array{0: PrintOption, 1: int|null}|null
     *
     * @throws LogicException Outside a transaction, where the lock would be gone before the answer is used.
     */
    public static function free(int $printOptionId): ?array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Free print stock is read inside the transaction that reserves it.');
        }

        $option = PrintOption::query()->whereKey($printOptionId)->lockForUpdate()->first();

        if ($option === null) {
            return null;
        }

        if ($option->stock === null) {
            return [$option, null];
        }

        return [$option, max(0, $option->stock - self::reservedUnderLock($option->id))];
    }

    /**
     * How many of a print size are held or taken, read as things are now,
     * for deciding. The caller holds the print size's row lock.
     *
     * @throws LogicException Outside a transaction.
     */
    public static function reservedUnderLock(int $printOptionId): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('What is reserved of a print size is counted, to decide, inside the transaction that holds its lock.');
        }

        return (int) Reservation::query()
            ->where('print_option_id', $printOptionId)
            ->whereIn('state', [ReservationState::Held->value, ReservationState::Taken->value])
            ->lockForUpdate()
            ->sum('quantity');
    }

    /**
     * How many of a print size are held or taken. A plain read: only good
     * for showing, never for deciding.
     */
    public static function reserved(int $printOptionId): int
    {
        return (int) Reservation::query()
            ->where('print_option_id', $printOptionId)
            ->whereIn('state', [ReservationState::Held->value, ReservationState::Taken->value])
            ->sum('quantity');
    }

    /**
     * How many of each of several print sizes are held or taken now, by
     * the print size's number; a size with none is left out. For showing
     * ("sold out"), never for deciding.
     *
     * @param  list<int>  $printOptionIds
     * @return array<int, int>
     */
    public static function reservedFor(array $printOptionIds): array
    {
        if ($printOptionIds === []) {
            return [];
        }

        return Reservation::query()
            ->whereIn('print_option_id', $printOptionIds)
            ->whereIn('state', [ReservationState::Held->value, ReservationState::Taken->value])
            ->groupBy('print_option_id')
            ->selectRaw('print_option_id, sum(quantity) as reserved')
            ->toBase()->pluck('reserved', 'print_option_id')
            ->map(fn (mixed $reserved): int => (int) $reserved)
            ->all();
    }

    /**
     * Whether none of a print size is left to show as on offer: its
     * recorded stock, less what is held or taken, is used up. A size with
     * no recorded stock never is.
     *
     * @param  array<int, int>  $reserved  From reservedFor().
     */
    public static function isSoldOut(PrintOption $option, array $reserved): bool
    {
        return $option->stock !== null && $option->stock - ($reserved[$option->id] ?? 0) <= 0;
    }

    /**
     * Narrows a query of print sizes to those isSoldOut() would not call
     * sold out, in the database: for listing and counting, never for
     * deciding.
     *
     * @param  Builder<PrintOption>  $prints
     */
    public static function whereNotSoldOut(Builder $prints): void
    {
        $prints->where(function (Builder $some): void {
            $some->whereNull('print_options.stock')
                ->orWhereRaw(
                    'print_options.stock > (select coalesce(sum(reservations.quantity), 0) from reservations where reservations.print_option_id = print_options.id and reservations.state in (?, ?))',
                    [ReservationState::Held->value, ReservationState::Taken->value],
                );
        });
    }
}
