<?php

namespace App\Shop\Checkout;

/**
 * What came of giving the gateway's facts to ApplyPayment.
 */
enum Applied: string
{
    /** The order became paid by this call. */
    case Paid = 'paid';

    /** The checkout was closed unpaid by this call, and what it held given up. */
    case Closed = 'closed';

    /** A refund was recorded or brought up to date by this call. */
    case Refunded = 'refunded';

    /** Nothing to change: it was done before, or the page is simply still open. */
    case NoChange = 'no_change';

    /** The facts do not add up. The order needs a person; nothing was paid or released. */
    case NeedsAttention = 'needs_attention';

    /** No checkout of this site has that reference. Nothing was read further or written. */
    case UnknownCheckout = 'unknown_checkout';

    /** Whether the facts were dealt with, so that a message stating them is finished. */
    public function isSettled(): bool
    {
        return $this !== self::UnknownCheckout;
    }
}
