<?php

namespace App\Pages;

use App\Models\Page;
use App\Support\ReservedPaths;
use LogicException;

/**
 * The pages the site itself needs her words for: About, Contact, and any
 * page added in code that shows words she can edit (docs/adding-pages.md).
 *
 * Each is an ordinary studio page, found by a fixed key: its address
 * (`slug`), which is given when the page is made and never changes. It is
 * marked as part of the site (`is_system`), so it cannot be moved to the
 * trash, and it starts as a draft with no words: she writes them, and the
 * page that uses them shows them only once she has put them on the site
 * (App\Site\PublicCatalog::page()).
 *
 * provision() is the one way they are made, and it only ever adds what is
 * missing. A page that exists, written or not, on the site or not, even in
 * the trash, is left exactly as it is: no deploy, update or repeat run
 * overwrites a word of hers. It runs with the database seeder
 * (PageSeeder, `php artisan db:seed --force`), which every deploy may
 * repeat.
 *
 * A key other than `about` is the first part of an address the
 * application answers itself (the page's own route), so it must be in
 * App\Support\ReservedPaths: no page she makes can take it, and the stored
 * page is never served at `/{key}` by the pages' fallback route, only by
 * the route that asks for it.
 */
final class SystemPages
{
    /**
     * Key (the page's fixed address) => the title it is made with. She may
     * change the title afterwards.
     *
     * @var array<string, string>
     */
    public const PAGES = [
        'about' => 'About',
        'contact' => 'Contact',
        // Her words above the commission request form (D-172).
        'commissions' => 'Commissions',
    ];

    /** Served as her own page at /about, by the pages' fallback route. */
    private const OWN_ADDRESS = ['about'];

    /**
     * Makes the pages that have never existed. Safe to repeat.
     *
     * @param  array<string, string>  $pages  Key => title; the registered ones unless given.
     * @return list<string> The keys of the pages this call made.
     *
     * @throws LogicException For a key that a page of hers could also take.
     */
    public static function provision(array $pages = self::PAGES): array
    {
        $made = [];

        foreach ($pages as $key => $title) {
            if (! in_array($key, self::OWN_ADDRESS, true) && ! ReservedPaths::contains($key)) {
                throw new LogicException("The page [{$key}] needs its address reserved in App\\Support\\ReservedPaths first.");
            }

            // Also one in the trash: it existed, so it is hers to restore.
            if (Page::withTrashed()->where('slug', $key)->exists()) {
                continue;
            }

            (new Page)->forceFill(['title' => $title, 'slug' => $key, 'is_system' => true])->save();
            $made[] = $key;
        }

        return $made;
    }
}
