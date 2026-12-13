<?php

namespace App\Enums;

/**
 * How a piece from a series is ordered (D-164, D-171): bought directly
 * like anything else, or asked for first, so that Cornelia approves and
 * prices it before an invitation to pay.
 */
enum SeriesOrderMode: string
{
    case Direct = 'direct';
    case ApprovedFirst = 'approved_first';

    public function label(): string
    {
        return match ($this) {
            self::Direct => 'Bought directly',
            self::ApprovedFirst => 'Approved by you first',
        };
    }
}
