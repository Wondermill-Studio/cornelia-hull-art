<?php

namespace App\Support;

/**
 * The first parts of the site's own addresses, which a page's address must
 * never take: a page is served at `/{slug}`, so a page called "Studio" or
 * "Login" would otherwise hide the studio or the sign-in page, or be hidden
 * by them. Page::uniqueSlugFor() passes over these and adds a number
 * instead ("studio-2"), as it does for an address another page has.
 *
 * Pieces are served under `/artwork/{slug}`, their own folder, so their
 * addresses cannot collide with these and are not checked.
 *
 * `about` and `contact` are not here: they are her own pages' addresses.
 * tests/Feature/Catalog/ReservedPathsTest.php checks that the first part of
 * every address the application answers is in the list, so it cannot fall
 * behind the routes.
 */
final class ReservedPaths
{
    public const LIST = [
        '.well-known',
        '_inertia',
        'account',
        'api',
        'artwork',
        'assets',
        'build',
        'e2e',
        'email',
        'favicon.ico',
        'forgot-password',
        'gallery',
        'invitation',
        'link',
        'login',
        'logout',
        'passkeys',
        'register',
        'reset-password',
        'robots.txt',
        'set-up',
        'sitemap.xml',
        'storage',
        'studio',
        'styleguide',
        'two-factor-challenge',
        'up',
        'uploads',
        'user',
    ];

    public static function contains(string $slug): bool
    {
        return in_array(mb_strtolower(trim($slug, " \t\n\r\0\x0B/")), self::LIST, true);
    }
}
