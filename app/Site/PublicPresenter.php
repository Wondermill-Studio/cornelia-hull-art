<?php

namespace App\Site;

use App\Enums\Availability;
use App\Enums\SalesMethod;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\Subject;
use App\Pages\PageBodyRenderer;
use App\Photos\PhotoPublisher;
use App\Shop\Cart\Cart;
use App\Shop\PrintStock;
use App\Site\Views\ImageView;
use App\Site\Views\LinkView;
use App\Site\Views\PageView;
use App\Site\Views\PieceCard;
use App\Site\Views\PieceDetail;
use App\Site\Views\PrintView;
use App\Site\Views\ShareImage;
use App\Support\RichText;
use App\Support\SiteSettings;

/**
 * Turns the public catalog's records into the views public pages are
 * given (App\Site\Views): the only place that decides which fields of a
 * piece, a photograph or a page leave the server. Never the private note,
 * source references, file names, checksums, who uploaded what, lock
 * versions, curation order or record ids. Never how a piece is sold, how
 * many prints are recorded as in stock, or anything of a hold or an order.
 *
 * A price is shown exactly when the shop is on (D-131), and then only of
 * what is offered at a set price: a piece that is shown only has none.
 * What can be put in a cart from the piece's page is decided here too
 * (purchase(), and each print's `canBuy`).
 *
 * Every image address comes from PhotoPublisher::url(); a photograph it
 * gives no address for is not shown. A page's main text, pictures and
 * all, comes from PageBodyRenderer::forSite(), which asks the same.
 */
final class PublicPresenter
{
    public function __construct(
        private readonly PhotoPublisher $publisher,
        private readonly PageBodyRenderer $pageBody,
    ) {}

    /**
     * Prices are shown exactly when the shop is on (D-131).
     */
    public static function showsPrices(): bool
    {
        return app(SiteSettings::class)->shopEnabled();
    }

    /**
     * The image of one public photograph, or null if PhotoPublisher does not
     * publish it.
     */
    public function image(Photograph $photo, Artwork $piece): ?ImageView
    {
        /** @var array<string, mixed> $sizes */
        $sizes = is_array($photo->sizes) ? $photo->sizes : [];
        $candidates = [];

        foreach ($sizes as $name => $size) {
            $width = is_array($size) && is_int($size['width'] ?? null) ? $size['width'] : 0;
            $height = is_array($size) && is_int($size['height'] ?? null) ? $size['height'] : 0;
            $url = $width > 0 && $height > 0 ? $this->publisher->url($photo, (string) $name) : null;

            if ($url !== null) {
                $candidates[] = ['url' => $url, 'width' => $width, 'height' => $height];
            }
        }

        if ($candidates === []) {
            return null;
        }

        // Smallest first; a small photograph's sizes can all be the same
        // width (they are never enlarged), so each width is offered once.
        usort($candidates, fn (array $a, array $b) => $a['width'] <=> $b['width']);
        $byWidth = [];

        foreach ($candidates as $candidate) {
            $byWidth[$candidate['width']] ??= $candidate;
        }

        $largest = end($candidates);
        // The middle size for browsers that ignore srcset; the largest one
        // gives the true size, so it is never shown larger than it is.
        $default = $candidates[intdiv(count($candidates), 2)];
        $label = trim((string) $photo->label);
        $alt = trim((string) $photo->alt_text);

        return new ImageView(
            src: $default['url'],
            srcSet: implode(', ', array_map(fn (array $c) => $c['url'].' '.$c['width'].'w', $byWidth)),
            width: $largest['width'],
            height: $largest['height'],
            alt: $alt !== '' ? $alt : ($label !== '' ? "{$piece->title}, {$label}" : $piece->title),
            label: $label !== '' ? $label : null,
            fullSrc: $largest['url'],
        );
    }

    /**
     * The piece's published photographs, in her order.
     *
     * @return list<ImageView>
     */
    public function images(Artwork $piece): array
    {
        $images = [];

        foreach ($piece->photographs as $photo) {
            if (($image = $this->image($photo, $piece)) !== null) {
                $images[] = $image;
            }
        }

        return $images;
    }

    /**
     * The picture a link to the site is previewed with (Open Graph): one
     * published size of the piece's first public photograph, at the address
     * PhotoPublisher serves it from, with that size's true width and
     * height. Never cropped or made again for the purpose. The middle size
     * (up to 1200 pixels) when it exists, since previews are small; else
     * the largest there is.
     */
    public function shareImage(Artwork $piece): ?ShareImage
    {
        foreach ($piece->photographs as $photo) {
            /** @var array<string, mixed> $sizes */
            $sizes = is_array($photo->sizes) ? $photo->sizes : [];

            foreach (['gallery', 'full', 'thumbnail'] as $name) {
                $size = $sizes[$name] ?? null;
                $width = is_array($size) && is_int($size['width'] ?? null) ? $size['width'] : 0;
                $height = is_array($size) && is_int($size['height'] ?? null) ? $size['height'] : 0;
                $url = $width > 0 && $height > 0 ? $this->publisher->url($photo, $name) : null;

                if ($url !== null) {
                    $alt = trim((string) $photo->alt_text);

                    return new ShareImage(SearchEngines::absolute($url), $width, $height, $alt !== '' ? $alt : $piece->title);
                }
            }
        }

        return null;
    }

    public function card(Artwork $piece): ?PieceCard
    {
        $cover = $this->images($piece)[0] ?? null;

        if ($cover === null || $piece->slug === null) {
            return null;
        }

        return new PieceCard(
            slug: $piece->slug,
            href: self::pieceHref($piece->slug),
            title: $piece->title,
            image: $cover,
            medium: self::text($piece->medium),
            year: self::text($piece->year),
            status: self::status($piece->availability),
            price: $this->price($piece),
            summary: self::text($piece->summary),
        );
    }

    /**
     * @param  iterable<Artwork>  $pieces
     * @return list<PieceCard>
     */
    public function cards(iterable $pieces): array
    {
        $cards = [];

        foreach ($pieces as $piece) {
            if (($card = $this->card($piece)) !== null) {
                $cards[] = $card;
            }
        }

        return $cards;
    }

    public function detail(Artwork $piece): PieceDetail
    {
        $collection = $piece->category;
        // What is left of a print size is its recorded stock less what
        // buyers hold or have bought (App\Shop\PrintStock): the stock
        // number itself is never counted down.
        $reserved = PrintStock::reservedFor(array_values($piece->printOptions->pluck('id')->map(intval(...))->all()));
        $shop = self::showsPrices();
        $canBuyPrints = false;
        $prints = [];

        foreach ($piece->printOptions as $print) {
            if (! $print->is_active || trim($print->label) === '') {
                continue;
            }

            $soldOut = PrintStock::isSoldOut($print, $reserved);
            $canBuy = $shop && ! $soldOut && $print->price_cents > 0;
            $canBuyPrints = $canBuyPrints || $canBuy;
            $prints[] = new PrintView(
                label: trim($print->label),
                price: $shop ? self::money($print->price_cents) : null,
                soldOut: $soldOut ? true : null,
                canBuy: $canBuy ? true : null,
            );
        }

        $canBuyOriginal = $shop && $piece->canBeBought();

        return new PieceDetail(
            slug: (string) $piece->slug,
            title: $piece->title,
            views: $this->images($piece),
            availability: $piece->availability->label(),
            status: self::status($piece->availability),
            summary: self::text($piece->summary),
            description: self::richText($piece->description),
            collection: $collection !== null ? new LinkView($collection->name, GalleryFilters::href($collection->slug, null)) : null,
            subjects: array_values($piece->subjects
                ->map(fn (Subject $subject) => new LinkView($subject->name, GalleryFilters::href(null, $subject->slug)))
                ->all()),
            year: self::text($piece->year),
            medium: self::text($piece->medium),
            support: self::text($piece->support),
            dimensions: self::text($piece->dimensions),
            price: $this->price($piece),
            prints: $prints,
            canBuy: $canBuyOriginal ? true : null,
            cart: $canBuyOriginal || $canBuyPrints ? [
                'href' => route('cart.add', absolute: false),
                'quantityMax' => Cart::maxQuantity(),
            ] : null,
        );
    }

    public function page(Page $page): PageView
    {
        return new PageView(
            slug: (string) $page->slug,
            title: $page->title,
            intro: self::text($page->intro),
            body: $this->bodyBlocks($page),
        );
    }

    /**
     * A page's main text through the one function that shows it on the site
     * (PageBodyRenderer::forSite(), D-133), or null when it has neither
     * words nor a public picture.
     *
     * @return list<array<string, mixed>>|null
     */
    private function bodyBlocks(Page $page): ?array
    {
        $blocks = $this->pageBody->forSite($page);

        foreach ($blocks as $block) {
            if ($block['type'] !== 'text' || trim(strip_tags((string) $block['html'])) !== '') {
                return $blocks;
            }
        }

        return null;
    }

    public static function pieceHref(string $slug): string
    {
        return route('artwork.show', ['slug' => $slug], absolute: false);
    }

    public static function pageHref(string $slug): string
    {
        return '/'.$slug;
    }

    /**
     * A plain-text description for search engines and link previews: the
     * first words of the text, at most 160 characters.
     */
    public static function description(?string $text): ?string
    {
        $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', (string) $text)), ENT_QUOTES | ENT_HTML5)));

        if ($plain === '') {
            return null;
        }

        return mb_strlen($plain) <= 160 ? $plain : rtrim(mb_substr($plain, 0, 157)).'…';
    }

    /**
     * Whole dollars when there are no cents: "$120", "$1,200.50".
     */
    public static function money(?int $cents): ?string
    {
        if ($cents === null) {
            return null;
        }

        $decimals = $cents % 100 === 0 ? 0 : 2;

        return '$'.number_format($cents / 100, $decimals);
    }

    private function price(Artwork $piece): ?string
    {
        // Only of a piece offered at a set price: one that is shown only
        // has no price on the site, whatever is recorded for it.
        if (! self::showsPrices() || $piece->sales_method !== SalesMethod::FixedPrice || ! in_array($piece->availability, [Availability::Available, Availability::OnHold], true)) {
            return null;
        }

        return self::money($piece->price_cents);
    }

    private static function status(Availability $availability): ?string
    {
        return match ($availability) {
            Availability::Available => 'available',
            Availability::OnHold => 'on-hold',
            Availability::Sold => 'sold',
            Availability::NotForSale => null,
        };
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * A piece's description, cleaned again on the way out with the options
     * its column's cast uses (App\Casts\CleanRichText: no pictures), so
     * text written past the model (a raw update, an import, a restored
     * backup) is made harmless too, and no image address reaches the page
     * but PhotoPublisher's. Null when it has no words.
     */
    private static function richText(?string $html): ?string
    {
        $html = trim(RichText::clean($html, pictures: false));

        return trim(strip_tags($html)) === '' ? null : $html;
    }
}
