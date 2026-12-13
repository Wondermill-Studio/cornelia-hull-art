<?php

namespace App\Inquiries;

use Carbon\CarbonInterface;

/**
 * When a Contact page's form was made, signed so that it cannot be made up:
 * "{unix time}.{signature}". The form sends it back, and a form sent sooner
 * than a person could have written a message, or by something that never
 * loaded the page, is not accepted (ReceiveInquiry).
 *
 * It says nothing about the visitor and is tied to no session: only the
 * time, signed with the application key. The same stamp can be sent again
 * until it is too old, which the limits per address and per day bound.
 */
final class InquiryStamp
{
    public const VALID = 'valid';

    public const TOO_SOON = 'too-soon';

    /** Missing, made up, changed, from the future or too old. */
    public const UNUSABLE = 'unusable';

    public static function issue(?CarbonInterface $at = null): string
    {
        $time = ($at ?? now())->getTimestamp();

        return $time.'.'.self::sign($time);
    }

    /**
     * @return self::VALID|self::TOO_SOON|self::UNUSABLE
     */
    public static function check(mixed $stamp): string
    {
        if (! is_string($stamp) || preg_match('/^([1-9][0-9]{0,11})\.([0-9a-f]{64})$/', $stamp, $match) !== 1) {
            return self::UNUSABLE;
        }

        $time = (int) $match[1];

        if (! hash_equals(self::sign($time), $match[2])) {
            return self::UNUSABLE;
        }

        $age = now()->getTimestamp() - $time;

        if ($age < 0 || $age > self::maxSeconds()) {
            return self::UNUSABLE;
        }

        return $age < self::minSeconds() ? self::TOO_SOON : self::VALID;
    }

    public static function minSeconds(): int
    {
        return max(0, (int) config('site.inquiries.min_seconds', 3));
    }

    public static function maxSeconds(): int
    {
        return max(1, (int) config('site.inquiries.stamp_hours', 24)) * 3600;
    }

    private static function sign(int $time): string
    {
        return hash_hmac('sha256', 'inquiry-form|'.$time, (string) config('app.key'));
    }
}
