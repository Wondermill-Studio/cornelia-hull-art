<?php

namespace App\Shop\Checkout;

/**
 * Where a visitor who pressed "Pay" is to go next.
 */
enum StartStatus: string
{
    /** Send her to the payment page (CheckoutStart::$payAt). */
    case PayAt = 'pay_at';

    /** Something changed since the cart was filled: nothing was ordered or held. Show her what (CheckoutStart::$changes). */
    case Changed = 'changed';

    /**
     * The gateway did not answer. The order is written and what it holds is
     * kept, because a payment page may exist. Ask her to try again: the
     * same form, with the same submission key.
     */
    case TryAgain = 'try_again';

    /**
     * This order will not be paid: the gateway refused to make a payment
     * page, or the page closed unpaid. Nothing is held. A new attempt is a
     * new form with a new submission key.
     */
    case NotCompleted = 'not_completed';

    /** The order is past paying for: show her its own page, which says where it stands. */
    case SeeOrder = 'see_order';

    /**
     * The visitor this came from, or the network address, already has as
     * many unpaid orders waiting as one may (`shop.holds.max_unpaid`,
     * `shop.holds.max_unpaid_per_address`). Nothing was
     * written. She can pay for one of them or wait for one to run out.
     */
    case TooManyUnpaid = 'too_many_unpaid';

    /** The site cannot take payment at all (no gateway is set up). Nothing was ordered or held. */
    case CannotTakePayment = 'cannot_take_payment';
}
