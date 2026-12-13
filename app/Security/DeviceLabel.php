<?php

namespace App\Security;

/**
 * A short, readable name for a browser, from its User-Agent header: "Chrome
 * on Windows". Shown in the list of trusted devices so a person can tell
 * them apart. It is only a label: nothing is decided by it, and a browser
 * can claim to be anything.
 */
final class DeviceLabel
{
    private const BROWSERS = [
        '/Edg(e|A|iOS)?\//' => 'Edge',
        '/OPR\/|Opera|OPiOS/' => 'Opera',
        '/Firefox\/|FxiOS/' => 'Firefox',
        '/Chrome\/|CriOS/' => 'Chrome',
        '/Safari\//' => 'Safari',
    ];

    private const SYSTEMS = [
        '/iPhone/' => 'iPhone',
        '/iPad/' => 'iPad',
        '/Android/' => 'Android',
        '/CrOS/' => 'Chromebook',
        '/Macintosh|Mac OS X/' => 'Mac',
        '/Windows/' => 'Windows',
        '/Linux/' => 'Linux',
    ];

    public static function fromUserAgent(?string $userAgent): string
    {
        $userAgent = (string) $userAgent;

        $browser = self::first(self::BROWSERS, $userAgent);
        $system = self::first(self::SYSTEMS, $userAgent);

        return match (true) {
            $browser !== null && $system !== null => "{$browser} on {$system}",
            $browser !== null => $browser,
            $system !== null => "A browser on {$system}",
            default => 'An unknown browser',
        };
    }

    /**
     * @param  array<string, string>  $patterns
     */
    private static function first(array $patterns, string $userAgent): ?string
    {
        foreach ($patterns as $pattern => $name) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $name;
            }
        }

        return null;
    }
}
