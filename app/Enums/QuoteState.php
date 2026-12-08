<?php

namespace App\Enums;

use App\Enums\Concerns\HasTransitions;

/**
 * Where an agreed quote and its invitation to pay stand (plan section 9).
 *
 * - sent: the invitation can be paid, until its date.
 * - being_withdrawn: it was withdrawn, replaced or ran out while a payment
 *   page was open for it and the gateway could not yet confirm the page
 *   closed. It can no longer be opened, but may still turn out paid.
 * - withdrawn, replaced, expired: over. Final.
 * - paid: an order made from it was paid. Final.
 */
enum QuoteState: string
{
    use HasTransitions;

    case Sent = 'sent';
    case BeingWithdrawn = 'being_withdrawn';
    case Withdrawn = 'withdrawn';
    case Replaced = 'replaced';
    case Expired = 'expired';
    case Paid = 'paid';

    /** Whether a request's one place for a quote is taken by this one: it can be paid, may still turn out paid, or was. */
    public function isLive(): bool
    {
        return in_array($this, [self::Sent, self::BeingWithdrawn, self::Paid], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'Waiting to be paid',
            self::BeingWithdrawn => 'Being withdrawn',
            self::Withdrawn => 'Withdrawn',
            self::Replaced => 'Replaced by a newer quote',
            self::Expired => 'Ran out',
            self::Paid => 'Paid',
        };
    }

    /**
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Sent => [self::BeingWithdrawn, self::Withdrawn, self::Replaced, self::Expired, self::Paid],
            self::BeingWithdrawn => [self::Withdrawn, self::Replaced, self::Expired, self::Paid],
            self::Withdrawn, self::Replaced, self::Expired, self::Paid => [],
        };
    }
}
