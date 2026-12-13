<?php

namespace App\Enums;

/**
 * Where a visitor's request stands: waiting for Cornelia, answered with a
 * quote, declined (she was told so by email), or closed (put away without
 * a word to her; it can be opened again). Whether the quote was paid is
 * the quote's and the order's to say, not the request's (D-166). What
 * Cornelia is shown is one plain status made from all three
 * (App\Shop\Requests\RequestStatus).
 */
enum RequestState: string
{
    case Waiting = 'waiting';
    case Quoted = 'quoted';
    case Declined = 'declined';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting for you',
            self::Quoted => 'Quote sent',
            self::Declined => 'Declined',
            self::Closed => 'Closed',
        };
    }
}
