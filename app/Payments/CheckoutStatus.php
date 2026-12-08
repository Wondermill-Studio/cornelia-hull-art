<?php

namespace App\Payments;

/**
 * What a provider says of a payment page: still open, gone through to its
 * end, or closed. "Complete" alone is not "paid"; CheckoutFacts::$paid
 * says whether the money was taken.
 */
enum CheckoutStatus: string
{
    case Open = 'open';
    case Complete = 'complete';
    case Expired = 'expired';
}
