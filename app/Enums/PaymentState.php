<?php

namespace App\Enums;

use App\Enums\Concerns\HasTransitions;

/**
 * Whether an order has been paid for (plan section 8). Kept apart from
 * sending and from cancelling. Changed only on the gateway's word, by the
 * named methods of App\Models\Order.
 *
 * "Not completed" is said only once the payment page is known to be closed
 * unpaid, and is final: a payment reported for such an order does not add
 * up and is brought to the studio's attention instead (plan section 6).
 * A refund never leads back to "paid".
 */
enum PaymentState: string
{
    use HasTransitions;

    case Waiting = 'waiting';
    case Paid = 'paid';
    case PartlyRefunded = 'partly_refunded';
    case Refunded = 'refunded';
    case NotCompleted = 'not_completed';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting for payment',
            self::Paid => 'Paid',
            self::PartlyRefunded => 'Partly refunded',
            self::Refunded => 'Refunded',
            self::NotCompleted => 'Not completed',
        };
    }

    /**
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Waiting => [self::Paid, self::NotCompleted],
            self::Paid => [self::PartlyRefunded, self::Refunded],
            self::PartlyRefunded => [self::Refunded],
            self::Refunded, self::NotCompleted => [],
        };
    }

    /** Money was taken for the order, whatever was given back since. */
    public function wasPaid(): bool
    {
        return in_array($this, [self::Paid, self::PartlyRefunded, self::Refunded], true);
    }
}
