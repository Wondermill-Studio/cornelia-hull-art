<?php

namespace App\Enums;

/**
 * Where a shipment stands. "Mark as sent" in the studio writes one that is
 * sent; the other two leave room for a provider that reports its own
 * progress (D-176).
 */
enum ShipmentStatus: string
{
    case Preparing = 'preparing';
    case Sent = 'sent';
    case Delivered = 'delivered';

    public function label(): string
    {
        return match ($this) {
            self::Preparing => 'Being prepared',
            self::Sent => 'Sent',
            self::Delivered => 'Delivered',
        };
    }
}
