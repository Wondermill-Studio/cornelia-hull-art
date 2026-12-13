<?php

namespace App\Enums;

use App\Enums\Concerns\HasTransitions;

/**
 * What an order holds of a piece or a print size (plan section 5).
 *
 * - held: from the start of checkout until its payment page is known to
 *   be paid or closed. Time passing alone never ends a hold.
 * - taken: paid for.
 * - released: no longer counts. A hold is released when its checkout is
 *   known closed. Something taken is given back only by a person, by hand
 *   (a refund never does it, plan section 6).
 */
enum ReservationState: string
{
    use HasTransitions;

    case Held = 'held';
    case Taken = 'taken';
    case Released = 'released';

    public function label(): string
    {
        return match ($this) {
            self::Held => 'Held for a buyer',
            self::Taken => 'Bought',
            self::Released => 'Given up',
        };
    }

    /**
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Held => [self::Taken, self::Released],
            self::Taken => [self::Released],
            self::Released => [],
        };
    }

    /** Counts against the piece or the stock. */
    public function isLive(): bool
    {
        return $this !== self::Released;
    }
}
