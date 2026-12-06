<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * How long until a moment, in words that do not depend on anyone's time
 * zone: "1 minute", "40 minutes", "1 hour", "23 hours". Rounded up, so a
 * pause is never said to end sooner than it does. For messages on screen
 * that cannot know the time on her laptop.
 */
final class WaitInWords
{
    public static function until(CarbonInterface $moment): string
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($moment, false) / 60));

        if ($minutes < 60) {
            return $minutes === 1 ? '1 minute' : $minutes.' minutes';
        }

        $hours = (int) ceil($minutes / 60);

        return $hours === 1 ? '1 hour' : $hours.' hours';
    }
}
