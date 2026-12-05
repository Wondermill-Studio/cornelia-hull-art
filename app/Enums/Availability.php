<?php

namespace App\Enums;

/**
 * Whether a piece can be bought. "On hold" is set only by the shop (Phase 5)
 * and is not offered in the studio form; see studioChoices().
 */
enum Availability: string
{
    case NotForSale = 'not_for_sale';
    case Available = 'available';
    case OnHold = 'on_hold';
    case Sold = 'sold';

    public function label(): string
    {
        return match ($this) {
            self::NotForSale => 'Not for sale',
            self::Available => 'Available',
            self::OnHold => 'On hold',
            self::Sold => 'Sold',
        };
    }

    /**
     * What Cornelia may set by hand in this phase.
     *
     * @return list<self>
     */
    public static function studioChoices(): array
    {
        return [self::NotForSale, self::Available, self::Sold];
    }
}
