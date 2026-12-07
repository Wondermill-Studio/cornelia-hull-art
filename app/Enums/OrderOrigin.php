<?php

namespace App\Enums;

/**
 * Where an order came from. An order is not made only from a cart (D-178):
 * a quote makes one too, and an auction may one day.
 */
enum OrderOrigin: string
{
    case Cart = 'cart';
    case Quote = 'quote';

    public function label(): string
    {
        return match ($this) {
            self::Cart => 'Bought on the site',
            self::Quote => 'Paid from an invitation',
        };
    }
}
