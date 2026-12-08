<?php

namespace App\Enums;

/**
 * Why an order needs a person to look at it (plan section 6, step 4). The
 * label is the short reason; what happened and what the site did is
 * written beside it in sentences, on the order.
 *
 * An order shows one reason at a time, the gravest: gravity() ranks them,
 * and a graver reason takes the place of a lesser one that is still open
 * (App\Models\Order::raiseAttention()), whose sentences are kept below
 * the new ones. "The provider could not be reached" must never hide
 * "money was taken and it does not add up".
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

    /** A message about its payment has failed to apply again and again. */
    case MessageNotApplied = 'message_not_applied';

    /** The provider denies knowing a payment page the site recorded. */
    case PageNotFound = 'page_not_found';

    /** The buyer's bank disputes the payment or has taken it back. */
    case Disputed = 'payment_disputed';

    /** A refund the site closed an unpaid order on did not go through after all. */
    case RefundNotGivenBack = 'refund_not_given_back';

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
            self::MessageNotApplied => 'A message about the payment could not be applied',
            self::PageNotFound => 'The payment provider does not know this order\'s payment page',
            self::Disputed => 'The buyer\'s bank disputes the payment',
            self::RefundNotGivenBack => 'A refund did not go through after the order was closed',
        };
    }

    /**
     * How grave: a higher number takes the place of a lower one that is
     * still open. Nothing known about the money (1), something is wrong
     * and no money is known to be at stake (2), money was or may have
     * been taken and it does not add up (3), money is being taken back (4).
     */
    public function gravity(): int
    {
        return match ($this) {
            self::HeldTooLong, self::MessageNotApplied => 1,
            self::Other, self::PageNotFound, self::PaymentIncomplete => 2,
            self::AmountMismatch, self::CurrencyMismatch, self::WrongOrder, self::PaidAfterClosed, self::QuoteWithdrawn, self::RefundNotGivenBack => 3,
            self::Disputed => 4,
        };
    }

    /**
     * @return list<self>
     */
    public function lesser(): array
    {
        return array_values(array_filter(self::cases(), fn (self $other): bool => $other->gravity() < $this->gravity()));
    }
}
