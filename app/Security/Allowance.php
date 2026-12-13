<?php

namespace App\Security;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A number of tries (or emails) allowed in a window, taken one at a time.
 *
 * take() adds one to the count and returns the new count in one atomic step
 * of the cache: Cache::add() opens the window (an insert that only one
 * request can win), Cache::increment() counts (in the database store, a
 * locked read and update in one transaction; the array store of the tests
 * runs in one process). So requests arriving at the same moment always get
 * different numbers, and of N in flight only those numbered up to the
 * limit go on. A request takes its turn first and only then does the costly
 * or risky thing (checks a password or a code, sends an email): checking
 * first and counting afterwards let every request in flight through.
 *
 * Not RateLimiter::increment(): when it reads 1 for a key it did not
 * create, it writes 1 back (to recover from a key that expired between its
 * two steps), and an increment by another request in between is lost. Here
 * the window is created with add() and then only ever incremented or
 * decremented.
 *
 * Stored exactly as RateLimiter stores its counts (same store, same cleaned
 * key, the window's end under "{key}:timer"), so RateLimiter::attempts(),
 * tooManyAttempts(), availableIn() and clear() read and reset these.
 */
final class Allowance
{
    /**
     * Takes one; returns its number in the current window (1 for the first).
     */
    public static function take(string $key, int $seconds): int
    {
        $key = RateLimiter::cleanRateLimiterKey($key);
        $cache = self::cache();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $cache->add($key.':timer', now()->addSeconds($seconds)->getTimestamp(), $seconds);
            $cache->add($key, 0, $seconds);

            $count = $cache->increment($key);

            // False only if the window ended between the two steps: open the
            // next one and take again.
            if ($count !== false) {
                return (int) $count;
            }
        }

        // The cache would not count: refuse rather than allow.
        return PHP_INT_MAX;
    }

    /**
     * Gives back one taken by this request, for a try that turned out right.
     * Never below zero, and never opens a window.
     */
    public static function giveBack(string $key): void
    {
        $key = RateLimiter::cleanRateLimiterKey($key);
        $cache = self::cache();

        if ((int) $cache->get($key, 0) > 0) {
            $cache->decrement($key);
        }
    }

    public static function count(string $key): int
    {
        return (int) RateLimiter::attempts($key);
    }

    /**
     * Seconds until the window ends (0 if there is none).
     */
    public static function secondsLeft(string $key): int
    {
        return RateLimiter::availableIn($key);
    }

    /**
     * The store RateLimiter uses (config cache.limiter, else the default).
     */
    private static function cache(): Repository
    {
        /** @var string|null $store */
        $store = config('cache.limiter');

        return Cache::store($store);
    }
}
