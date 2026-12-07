<?php

namespace App\Shop;

use App\Enums\ReservationState;
use App\Models\PrintOption;
use App\Models\Reservation;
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

        return [$option, max(0, $option->stock - self::reserved($option->id))];
    }

    /**
     * How many of a print size are held or taken now. Without a lock this
     * is only good for showing, never for deciding.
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
}
