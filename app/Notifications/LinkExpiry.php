<?php

namespace App\Notifications;

use Carbon\CarbonInterface;

/**
 * When an emailed link stops working, in words: "Tuesday 8 December at
 * 3:15 pm UTC". The time zone is named, since the reader may be elsewhere.
 */
final class LinkExpiry
{
    public static function words(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone((string) config('app.timezone'))->format('l j F \a\t g:i a T');
    }
}
