<?php

namespace App\Shop;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * The one way a state of the shop changes (plan section 6, step 3): a
 * single conditional UPDATE,
 *
 *     update orders set payment_state = 'paid', paid_at = ? where id = ? and payment_state in ('waiting')
 *
 * and the answer whether it changed a row. The states it may start from
 * come from the enum's own table (App\Enums\Concerns\HasTransitions), so a
 * change the table does not allow is never attempted. Because the
 * condition is part of the statement, the same change asked for twice, by
 * two requests at once or by a message delivered again, happens once: the
 * second finds no row to change and is told so.
 *
 * Nothing here decides whether a change should be made; the named methods
 * of the models (Order::markPaid(), Reservation::release()…) say which
 * change is meant, and their callers when.
 */
final class StateChange
{
    /**
     * @template TState of BackedEnum
     *
     * @param  TState  $to
     * @param  list<TState>  $from  The states it may start from.
     * @param  array<string, mixed>  $also  Other columns to set in the same statement (the time, a reference).
     * @return bool Whether this call made the change. False: it was already made, or is not allowed from where the record is.
     */
    public static function apply(Model $record, string $column, BackedEnum $to, array $from, array $also = []): bool
    {
        if ($from === [] || ! $record->exists) {
            return false;
        }

        $values = [$column => $to->value, ...$also];

        if ($record->usesTimestamps()) {
            $values[(string) $record->getUpdatedAtColumn()] = $record->freshTimestamp();
        }

        $changed = $record->newQueryWithoutScopes()
            ->whereKey($record->getKey())
            ->whereIn($column, array_map(fn (BackedEnum $state) => $state->value, $from))
            ->toBase()
            ->update($values);

        if ($changed !== 1) {
            return false;
        }

        // The model now holds what the database holds, and nothing left to save.
        $record->forceFill($values);
        $record->syncOriginalAttributes(array_keys($values));

        return true;
    }
}
