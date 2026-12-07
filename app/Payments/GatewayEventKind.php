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
    case Other = 'other';
}
