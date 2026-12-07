<?php

namespace App\Payments;

/**
 * What a message from the provider is about, in the shop's words. Every
 * implementation turns its provider's own kinds into these; one it has no
 * use for is "other", which is stored and applied as nothing.
 */
enum GatewayEventKind: string
{
    case CheckoutCompleted = 'checkout_completed';
    case CheckoutExpired = 'checkout_expired';
    case RefundChanged = 'refund_changed';

    /** The buyer's bank disputes the payment, or has taken it back (a chargeback). */
    case PaymentDisputed = 'payment_disputed';
    case Other = 'other';
}
