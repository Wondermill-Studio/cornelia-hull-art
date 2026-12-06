<?php

namespace App\Enums;

/**
 * Where a listing stands. The labels are the words Cornelia sees (D-074).
 */
enum ListingStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'On the site',
            self::Archived => 'Hidden',
        };
    }
}
