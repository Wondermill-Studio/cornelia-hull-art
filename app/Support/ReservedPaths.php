<?php

namespace App\Support;

/**
 * The first parts of the site's own addresses, which a page's address must
 * never take: a page is served at `/{slug}`, so a page called "Studio" or
 * "Login" would otherwise hide the studio or the sign-in page, or be hidden
 * by them. The one list, used both ways:
 *
 * - Page::uniqueSlugFor() passes over these and adds a number instead
 *   ("studio-2"), as it does for an address another page has (contains()).
 * - The public site's fallback route (App\Http\Controllers\Site\
 *   PageController), which no request for a real route reaches, serves a
 *   page only from an address that could be one (couldBePage()). So a page
 *   whose address is one of these, stored before the list had it, is never
 *   served or linked, even where no route answers that exact address
 *   (/artwork without a piece, /storage without a file).
 *
 * Pieces are served under `/artwork/{slug}`, their own folder, so their
 * addresses cannot collide with these and are not checked.
 *
 * `about` is not here: it is her own page's address. `contact` is: the
 * Contact page has a route of its own, for its form (ContactController),
 * and only the system page made with that address is ever shown there.
 * tests/Feature/Catalog/ReservedPathsTest.php checks that the first part of
 * every address the application answers is in the list, so it cannot fall
 * behind the routes. Folders and files the web server serves from public/
 * (themes, placeholders, fonts, icons) and names that common packages
 * would take are listed by hand. So is the address of a page that is
 * planned and not built yet, so that no page she makes meanwhile takes it
 * (docs/adding-pages.md); there is none at the moment.
 */
final class ReservedPaths
{
    /** @var list<string> */
    public const LIST = [
        '.well-known',
        '_inertia',
        'account',
        'android-chrome-192x192.png',
        'android-chrome-512x512.png',
        'api',
        'apple-touch-icon.png',
        'artwork',
        'assets',
        'build',
        'cart',
        'checkout',
        'commissions',
        'contact',
        'e2e',
        'email',
        'fake-gateway',
        'favicon-16x16.png',
        'favicon-32x32.png',
        'favicon.ico',
        'favicon.svg',
        'fonts',
        'forgot-password',
        'gallery',
        'horizon',
        'index.php',
        'invitation',
        'link',
        'livewire',
        'login',
        'logout',
        'made-to-order',
        'order',
        'passkeys',
        'payments',
        'placeholders',
        'pulse',
        'quote',
        'register',
        'request',
        'reset-password',
        'robots.txt',
        'sanctum',
        'set-up',
        'site.webmanifest',
        'sitemap.xml',
        'storage',
        'studio',
        'styleguide',
        'telescope',
        'themes',
        'two-factor-challenge',
        'up',
        'uploads',
        'user',
    ];

    public static function contains(string $slug): bool
    {
        return in_array(mb_strtolower(trim($slug, " \t\n\r\0\x0B/")), self::LIST, true);
    }

    /**
     * Whether an address could be one of her pages: one part, in the form
     * a page's address takes (lower-case words joined by hyphens), and not
     * reserved.
     */
    public static function couldBePage(string $path): bool
    {
        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $path) === 1 && ! self::contains($path);
    }
}
