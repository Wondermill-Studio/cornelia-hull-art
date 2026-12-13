<?php

namespace App\Enums;

/**
 * Whether one item of an order has been sent (plan section 8). Each item
 * has its own, so one can be sent or declined without the others (D-175);
 * an order's is worked out from its items (App\Models\Order::sendingState).
 * Never mixed with payment.
 */
enum SendingState: string
{
    case NotYet = 'not_yet';
    case ToSend = 'to_send';
    case Sent = 'sent';

    public function label(): string
    {
        return match ($this) {
            self::NotYet => 'Nothing to do yet',
            self::ToSend => 'To send',
            self::Sent => 'Sent',
        };
    }
}
