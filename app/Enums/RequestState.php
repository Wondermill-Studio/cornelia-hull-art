<?php

namespace App\Enums;

/**
 * Where a visitor's request stands: waiting for Cornelia, answered with a
 * quote, or declined. Whether the quote was paid is the quote's and the
 * order's to say, not the request's (D-166).
 */
enum RequestState: string
{
    case Waiting = 'waiting';
    case Quoted = 'quoted';
    case Declined = 'declined';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting for you',
            self::Quoted => 'Quote sent',
            self::Declined => 'Declined',
        };
    }
}
