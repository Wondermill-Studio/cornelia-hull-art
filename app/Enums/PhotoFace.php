<?php

namespace App\Enums;

/**
 * Which side of a piece a photograph shows, for the home page's "Turn it
 * over" (D-297). She chooses the two in the studio, under the photos; most
 * photographs have none. A piece keeps a front and a reverse only as a
 * pair (App\Saving\Concerns\SavesListedPhotos).
 */
enum PhotoFace: string
{
    case Front = 'front';
    case Reverse = 'reverse';

    /** The site's name for the side, in the studio and on the home page. */
    public function label(): string
    {
        return match ($this) {
            self::Front => 'Front',
            self::Reverse => 'Reverse',
        };
    }
}
