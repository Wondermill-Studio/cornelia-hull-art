<?php

namespace App\Enums;

use App\Enums\Concerns\HasTransitions;

/**
 * Where one attempt to pay stands (plan section 5).
 *
 * - starting: written with its idempotency key, before the gateway is
 *   asked. A payment page may or may not exist.
 * - open: the gateway's reference and the page's address are recorded.
 * - paid, closed: what the gateway said became of the page. Final.
 * - failed: the gateway refused outright to make a page; none exists. Final.
 * - ended: a person in the studio ended a checkout that never got further
 *   than "starting": its page, if one was ever made, was never recorded
 *   and never offered to the buyer, and its time has run out
 *   (App\Shop\Checkout\CloseCheckout::endUnoffered()). Final: it can
 *   never become open, so no page is ever offered for it afterwards.
 *
 * A checkout can be paid or closed only once it is open: one left
 * "starting" is first recovered with its key, which gives its reference.
 * "Paid" is never undone by a later "expired" message, and a payment
 * reported for a closed page changes nothing here: it does not add up.
 */
enum CheckoutState: string
{
    use HasTransitions;

    case Starting = 'starting';
    case Open = 'open';
    case Paid = 'paid';
    case Closed = 'closed';
    case Failed = 'failed';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Starting => 'Being set up',
            self::Open => 'Payment page open',
            self::Paid => 'Paid',
            self::Closed => 'Closed without payment',
            self::Failed => 'Could not be started',
            self::Ended => 'Ended by the studio before a payment page was offered',
        };
    }

    /**
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Starting => [self::Open, self::Failed, self::Ended],
            self::Open => [self::Paid, self::Closed],
            self::Paid, self::Closed, self::Failed, self::Ended => [],
        };
    }

    /** A payment may still come of it, or has. */
    public function isLive(): bool
    {
        return in_array($this, [self::Starting, self::Open, self::Paid], true);
    }
}
