<?php

namespace App\Enums;

/**
 * Why an order needs a person to look at it (plan section 6, step 4). The
 * label is the short reason; what happened and what the site did is
 * written beside it in sentences, on the order.
 */
enum AttentionReason: string
{
    case AmountMismatch = 'amount_mismatch';
    case CurrencyMismatch = 'currency_mismatch';
    case WrongOrder = 'wrong_order';
    case PaymentIncomplete = 'payment_incomplete';
    case PaidAfterClosed = 'paid_after_closed';
    case HeldTooLong = 'held_too_long';
    case QuoteWithdrawn = 'quote_withdrawn';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::AmountMismatch => 'The amount paid is not the amount of the order',
            self::CurrencyMismatch => 'The payment is in another currency',
            self::WrongOrder => 'The payment names another order',
            self::PaymentIncomplete => 'The payment is not complete',
            self::PaidAfterClosed => 'A payment arrived for an order that was closed',
            self::HeldTooLong => 'The payment could not be checked for a long time',
            self::QuoteWithdrawn => 'A withdrawn quote was paid before it could be closed',
            self::Other => 'Something did not add up',
        };
    }
}
