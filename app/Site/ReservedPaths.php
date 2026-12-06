<?php

namespace App\Site;

/**
 * First parts of addresses that belong to the application, never to one of
 * her pages: the public site's own pages, the studio, signing in, links in
 * emails, uploads, stored files, built assets and the theme scenery.
 *
 * Pages are served by the fallback route (App\Http\Controllers\Site\
 * PageController), which no request for a real route reaches, so a page
 * can never hide one of these. The list keeps it the other way round too:
 * a page whose address is one of these is never served from it, even
 * where no route answers that exact address (/artwork without a piece,
 * /storage without a file). tests/Feature/Site/PublicRoutesTest.php checks
 * that the first part of every GET route of the application is here.
 */
final class ReservedPaths
{
    /** @var list<string> */
    public const FIRST_SEGMENTS = [
        // The public site.
        'gallery', 'artwork',
        // The studio, signing in and accounts.
        'studio', 'login', 'logout', 'forgot-password', 'reset-password', 'two-factor-challenge',
        'email', 'user', 'passkeys', 'account', 'invitation', 'set-up', '.well-known',
        // Files, uploads, assets and review pages.
        'storage', 'uploads', 'build', 'themes', 'placeholders', 'fonts', 'styleguide',
        // The framework and tests.
        'up', '_inertia', 'e2e', 'sanctum', 'livewire', 'telescope', 'horizon', 'pulse',
        // Files the web server may have at the root.
        'favicon.ico', 'favicon.svg', 'apple-touch-icon.png', 'robots.txt', 'index.php',
    ];

    public static function isReserved(string $firstSegment): bool
    {
        return in_array(strtolower($firstSegment), self::FIRST_SEGMENTS, true);
    }

    /**
     * Whether an address could be one of her pages: one part, in the form
     * a page's address takes (lower-case words joined by hyphens), and not
     * reserved.
     */
    public static function couldBePage(string $path): bool
    {
        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $path) === 1 && ! self::isReserved($path);
    }
}
