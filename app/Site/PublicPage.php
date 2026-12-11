<?php

namespace App\Site;

use App\Models\Artwork;
use App\Models\Page;
use App\Models\Series;
use App\Shop\Cart\Cart;
use App\Site\Views\LinkView;
use App\Site\Views\ShareImage;
use App\Support\ReservedPaths;
use App\Support\SiteSettings;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Renders a public page with what every public page shares: the site's
 * name, its navigation and footer links, and what the document head says
 * about the page (resources/views/app.blade.php puts it in the first
 * response, so it is there for a search engine or a link preview that
 * runs no scripts).
 *
 * The head (D-148): the title and description; the page's one true
 * address (`canonical`, absolute, from the configured site address, never
 * from the request); a picture for link previews; and "noindex" when the
 * page is not one to list ("not found") or the site is not to be listed at
 * all (SearchEngines::allowed()). The picture is a published size of a
 * piece's first photograph, exactly as PhotoPublisher serves it: the
 * piece's own on its page, otherwise the first featured piece's. A site
 * with no public piece has none.
 *
 * Navigation is Home and Gallery, then "Made to order" while made to order
 * is offered (Site settings) and at least one series is on the site
 * (whether or not the shop is on: with it off the series are shown
 * without prices or buttons), then "Commissions" while
 * commission requests are taken, then About and Contact
 * when they are on the site, then the cart while the shop is on and
 * something is in it; the footer adds her other
 * published pages (the shipping, returns and privacy pages among them,
 * being pages of hers). There is no sign-in link on the public site.
 */
final class PublicPage
{
    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly PublicPresenter $presenter,
        private readonly SiteSettings $settings,
        private readonly Cart $cart,
    ) {}

    /** The name of the made-to-order pages, in the navigation and as their title. */
    public const MADE_TO_ORDER = 'Made to order';

    /** The name of the commission request page in the navigation, and its title until she gives her page another. */
    public const COMMISSIONS = 'Commissions';

    public static function siteName(): string
    {
        $name = config('site.defaults.site_name');

        return is_string($name) && $name !== '' ? $name : 'Cornelia Hull';
    }

    /**
     * @param  array<string, mixed>  $props
     * @param  string|null  $canonical  The page's own address on the site ("/gallery"); null for a page that has none ("not found") or has nothing on it to list (made to order with no series), which is then not to be listed.
     * @param  Artwork|Series|null  $piece  The public piece or series the page is about: its first photograph is the picture for link previews.
     */
    public function render(string $component, string $title, ?string $description, array $props = [], ?string $canonical = null, Artwork|Series|null $piece = null): Response
    {
        return Inertia::render($component, [
            ...$props,
            'site' => fn () => $this->chrome(),
            'meta' => fn () => array_filter([
                'title' => $title === '' ? self::siteName() : $title.' · '.self::siteName(),
                'description' => PublicPresenter::description($description),
                'canonical' => $canonical !== null ? SearchEngines::absolute($canonical) : null,
                'robots' => $canonical === null || ! SearchEngines::allowed() ? SearchEngines::NOINDEX : null,
                'image' => $canonical !== null ? $this->shareImage($piece)?->toArray() : null,
            ], fn ($value) => $value !== null),
        ]);
    }

    /**
     * The picture for link previews: the piece's first photograph, or the
     * first featured piece's when the page is not about one piece.
     */
    private function shareImage(Artwork|Series|null $piece): ?ShareImage
    {
        $piece ??= $this->catalog->featured()->first();

        return $piece !== null ? $this->presenter->shareImage($piece) : null;
    }

    /**
     * @return array{name: string, nav: list<LinkView>, footer: list<LinkView>}
     */
    public function chrome(): array
    {
        $pages = $this->catalog->pages();
        $system = [];
        $others = [];

        foreach ($pages as $page) {
            // Contact has a route of its own, for its form.
            if ($page->is_system && $page->slug === 'contact') {
                $system['contact'] = new LinkView($page->title, route('contact', absolute: false));

                continue;
            }

            // A page whose address belongs to the application is never linked.
            if (! ReservedPaths::couldBePage((string) $page->slug)) {
                continue;
            }

            $link = new LinkView($page->title, PublicPresenter::pageHref((string) $page->slug));

            if ($page->is_system && $page->slug === 'about') {
                $system['about'] = $link;
            } else {
                $others[] = $link;
            }
        }

        $main = array_values(array_filter([
            new LinkView('Home', route('home', absolute: false)),
            new LinkView('Gallery', route('gallery', absolute: false)),
            // Only while made to order is offered and a series is on the
            // site (PublicCatalog::hasSeries() is both); shop on or off.
            $this->catalog->hasSeries() ? new LinkView(self::MADE_TO_ORDER, route('made-to-order', absolute: false)) : null,
            // Only while commission requests are taken (Site settings).
            $this->settings->commissionsEnabled() ? new LinkView(self::COMMISSIONS, route('commissions', absolute: false)) : null,
            $system['about'] ?? null,
            $system['contact'] ?? null,
        ]));

        return [
            'name' => self::siteName(),
            'nav' => [...$main, ...$this->cartLink()],
            'footer' => [...array_slice($main, 1), ...$others],
        ];
    }

    /**
     * The link to the cart, only while the shop is on and something is in
     * the cart: "Cart (2)", with how many things. An empty cart has no
     * link (the page itself, /cart, is still there by its address); the
     * link comes and goes with the page's props, so it appears as soon as
     * something is added and leaves with the last line. Read from the visitor's
     * session, which the request has open anyway: it costs no query
     * unless she has an order waiting for its payment. It says nothing
     * about who she is.
     *
     * @return list<LinkView>
     */
    private function cartLink(): array
    {
        if (! $this->settings->shopEnabled()) {
            return [];
        }

        $this->cart->settle();
        $count = $this->cart->count();

        if ($count < 1) {
            return [];
        }

        return [new LinkView("Cart ({$count})", route('cart', absolute: false), $count)];
    }

    /**
     * The About page, if it is on the site.
     */
    public function about(): ?Page
    {
        return $this->catalog->page('about');
    }
}
