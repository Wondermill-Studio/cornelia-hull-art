<?php

namespace App\Site;

use App\Models\Page;
use App\Support\ReservedPaths;
use App\Support\SiteSettings;
use Generator;

/**
 * What the site tells search engines (D-149): whether it may be listed at
 * all, /robots.txt and /sitemap.xml.
 *
 * The sitemap lists exactly what the publication boundary allows, read
 * through PublicCatalog and nothing else: the home page, the gallery, each
 * public piece, each published page, Contact while it is on the site, and
 * the made-to-order list with each public series while made to order is
 * offered and there is one (a
 * series' page with a style chosen is the same page: its canonical address
 * has no style).
 * No gallery filter is listed (each is the gallery again, narrowed), and
 * nothing that is a draft, hidden or in the trash.
 *
 * No `lastmod` is given. A piece's and a page's "last changed" time moves
 * for changes that are not public (her private note, a photograph staged
 * for a later Save, autosaves of a page taken off the site), so it would
 * tell the outside when she was working on something; and there is no
 * stored time of the last public change. A sitemap without it is valid.
 *
 * Every address is built from the configured site address (APP_URL), never
 * from the request's Host header.
 */
final class SearchEngines
{
    public const NOINDEX = 'noindex, nofollow';

    /** Read this many rows at a time, so a large catalog is never held whole. */
    private const CHUNK = 200;

    /**
     * The studio, the addresses for signing in, and the shop's own
     * addresses (a visitor's cart, checkout, a buyer's order, the fake
     * payment page): not for crawlers. None of them is in the sitemap.
     */
    private const DISALLOWED = [
        '/studio',
        '/login',
        '/logout',
        '/forgot-password',
        '/reset-password',
        '/two-factor-challenge',
        '/invitation',
        '/set-up',
        '/link',
        '/account',
        '/email',
        '/user',
        '/uploads',
        '/cart',
        '/checkout',
        '/order',
        '/quote',
        '/request',
        '/fake-gateway',
    ];

    public function __construct(private readonly PublicCatalog $catalog) {}

    /**
     * Whether search engines may list the site (config site.allow_indexing):
     * on in production unless switched off, off everywhere else.
     */
    public static function allowed(): bool
    {
        return (bool) config('site.allow_indexing', false);
    }

    /**
     * An address on the site in full, from the configured site address. One
     * that is complete already (a stored photograph's) is left as it is.
     */
    public static function absolute(string $path): string
    {
        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }

        return rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }

    public function robots(): string
    {
        if (! self::allowed()) {
            return "User-agent: *\nDisallow: /\n";
        }

        $lines = ['User-agent: *'];

        foreach (self::DISALLOWED as $path) {
            $lines[] = 'Disallow: '.$path;
        }

        $lines[] = '';
        $lines[] = 'Sitemap: '.self::absolute('/sitemap.xml');

        return implode("\n", $lines)."\n";
    }

    /**
     * Every address the sitemap lists, in full, read a chunk at a time.
     *
     * @return Generator<int, string>
     */
    public function addresses(): Generator
    {
        yield self::absolute(route('home', absolute: false));
        yield self::absolute(route('gallery', absolute: false));

        foreach ($this->catalog->pages() as $page) {
            /** @var Page $page */
            if ($page->is_system && $page->slug === 'contact') {
                yield self::absolute(route('contact', absolute: false));
            } elseif (ReservedPaths::couldBePage((string) $page->slug)) {
                yield self::absolute(PublicPresenter::pageHref((string) $page->slug));
            }
        }

        // The commission request page, while requests are taken.
        if (app(SiteSettings::class)->commissionsEnabled()) {
            yield self::absolute(route('commissions', absolute: false));
        }

        // Made to order: the list and each public series, while it is
        // offered and there is one. An empty list is not listed (D-234).
        $series = $this->catalog->seriesQuery()->whereNotNull('series.slug')->inListOrder()->pluck('series.slug');

        if ($series->isNotEmpty()) {
            yield self::absolute(route('made-to-order', absolute: false));

            foreach ($series as $slug) {
                yield self::absolute(PublicPresenter::seriesHref((string) $slug));
            }
        }

        $pieces = $this->catalog->pieces()
            ->select(['artworks.id', 'artworks.slug'])
            ->whereNotNull('artworks.slug')
            ->toBase()
            ->lazyById(self::CHUNK, 'artworks.id', 'id');

        foreach ($pieces as $piece) {
            yield self::absolute(PublicPresenter::pieceHref((string) $piece->slug));
        }
    }

    /**
     * The sitemap as XML, written piece by piece (for a streamed answer).
     *
     * @return Generator<int, string>
     */
    public function sitemap(): Generator
    {
        yield '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        yield '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ($this->addresses() as $address) {
            yield '  <url><loc>'.htmlspecialchars($address, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc></url>'."\n";
        }

        yield '</urlset>'."\n";
    }
}
