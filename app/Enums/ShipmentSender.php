<?php

namespace App\Enums;

/**
 * Who sends a shipment. The studio today; a print provider one day
 * (D-176), named on the shipment itself.
 */
enum ShipmentSender: string
{
    case Studio = 'studio';
    case Provider = 'provider';

    public function label(): string
    {
        return match ($this) {
            self::Studio => 'Sent from the studio',
            self::Provider => 'Sent by the printer',
        };
    }
}
