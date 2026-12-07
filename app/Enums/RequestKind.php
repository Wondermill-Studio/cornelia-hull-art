<?php

namespace App\Enums;

/**
 * What a visitor asked for: a piece from a series, or an individual
 * commission. "Commission" means only the second (D-171).
 */
enum RequestKind: string
{
    case Series = 'series';
    case Commission = 'commission';

    public function label(): string
    {
        return match ($this) {
            self::Series => 'From a series',
            self::Commission => 'Commission',
        };
    }
}
