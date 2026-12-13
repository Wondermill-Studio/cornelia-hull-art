<?php

namespace App\Shop\Requests;

/**
 * What came of withdrawing a quote (App\Shop\Requests\Quotes::withdraw()).
 */
enum Withdrawal: string
{
    /** It can no longer be paid, and no payment page is open for it. */
    case Withdrawn = 'withdrawn';

    /**
     * Its invitation is closed, but the buyer has a payment page open
     * that the payment provider could not confirm closed. It may still
     * turn out paid. The site keeps trying.
     */
    case BeingWithdrawn = 'being_withdrawn';

    /** The buyer had paid, or paid before her page could be closed: the payment stands. */
    case Paid = 'paid';

    /** What the payment provider says about its order does not add up: the order needs a person. */
    case NeedsAttention = 'needs_attention';

    /** There was nothing to withdraw: it was withdrawn, replaced or had run out already. */
    case NotOpen = 'not_open';

    /** The shop was busy with it at that moment; nothing was changed. */
    case Busy = 'busy';
}
