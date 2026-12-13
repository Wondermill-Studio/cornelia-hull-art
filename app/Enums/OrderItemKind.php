<?php

namespace App\Enums;

/**
 * What a line of an order is: one of the three things the shop sells
 * (D-171).
 */
enum OrderItemKind: string
{
    case Original = 'original';
    case Print = 'print';
    case MadeToOrder = 'made_to_order';

    public function label(): string
    {
        return match ($this) {
            self::Original => 'Original',
            self::Print => 'Print',
            self::MadeToOrder => 'Made to order',
        };
    }
}
