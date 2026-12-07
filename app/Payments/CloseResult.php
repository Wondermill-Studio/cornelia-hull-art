<?php

namespace App\Payments;

/**
 * What came of asking a provider to close a payment page.
 *
 * - closed: it can no longer be paid, and was not.
 * - already_paid: too late; it was paid, and that payment stands.
 * - unknown: the provider could not be reached or did not say. Nothing is
 *   released on this answer.
 */
enum CloseResult: string
{
    case Closed = 'closed';
    case AlreadyPaid = 'already_paid';
    case Unknown = 'unknown';
}
