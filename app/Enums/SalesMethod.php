<?php

namespace App\Enums;

/**
 * How a piece is offered, kept apart from whether it can be had
 * (Availability) (D-178). Only a fixed-price piece needs a price. An
 * auction is to be a third case one day; nothing is built for it.
 */
enum SalesMethod: string
{
    case FixedPrice = 'fixed_price';
    case DisplayOnly = 'display_only';

    public function label(): string
    {
        return match ($this) {
            self::FixedPrice => 'For sale at a set price',
            self::DisplayOnly => 'Shown only',
        };
    }
}
