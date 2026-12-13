<?php

namespace App\Payments;

/**
 * What came of asking a provider to close a payment page.
 *
 * - closed: it can no longer be paid, and was not.
 * - already_paid: too late; it was paid, and that payment stands.
 * - unknown: the provider could not be reached or did not say. Nothing is
 *   released on this answer.
 * - not_found: the provider was reached and knows no such page. Nothing is
 *   released on this answer either: a page the site recorded and the
 *   provider denies is for a person to look at
 *   (App\Payments\Exceptions\CheckoutNotFound).
 */
enum CloseResult: string
{
    case Closed = 'closed';
    case AlreadyPaid = 'already_paid';
    case Unknown = 'unknown';
    case NotFound = 'not_found';
}
