<?php

namespace App\Shop\Checkout;

/**
 * What came of trying to close an order's unpaid checkout.
 */
enum Closing: string
{
    /** Known closed at the gateway, unpaid: the order is not completed and holds nothing. */
    case Closed = 'closed';

    /** It had been paid. The payment stands and was applied; nothing was closed or cancelled. */
    case Paid = 'paid';

    /**
     * The gateway could not be reached or did not say. Everything the
     * order holds is kept, and the attempt is to be made again.
     */
    case Kept = 'kept';

    /** What the gateway said does not add up: the order needs a person. Everything is kept. */
    case NeedsAttention = 'needs_attention';

    /** There was nothing to close: the order is paid, or not completed already. */
    case NothingToClose = 'nothing_to_close';
}
