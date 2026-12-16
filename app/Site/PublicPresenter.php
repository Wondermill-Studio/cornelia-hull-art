<?php

namespace App\Site;

use App\Enums\Availability;
use App\Enums\PhotoFace;
use App\Enums\SalesMethod;
use App\Models\Artwork;
use App\Models\ArtworkThumbnail;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\Series;
use App\Models\SeriesStyle;
use App\Models\Subject;
use App\Pages\PageBodyRenderer;
use App\Photos\PhotoPublisher;
use App\Shop\Cart\Cart;
use App\Shop\MadeToOrder\CustomerNotes;
use App\Shop\MadeToOrder\SeriesOffer;
use App\Shop\PrintStock;
use App\Site\Views\ImageView;
use App\Site\Views\LinkView;
use App\Site\Views\OriginalFlag;
use App\Site\Views\PageView;
use App\Site\Views\PieceCard;
use App\Site\Views\PieceDetail;
use App\Site\Views\PrintFlag;
use App\Site\Views\PrintView;
use App\Site\Views\SeriesCard;
use App\Site\Views\SeriesDetail;
use App\Site\Views\ShareImage;
use App\Site\Views\StyleChoice;
use App\Site\Views\TilePhoto;
use App\Support\RichText;
use App\Support\SiteSettings;
use Illuminate\Support\Str;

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
 * A made-to-order series is shown the same way: with the shop off its page
 * has its photographs, styles and words, and neither price nor button.
 * What can be put in a cart from the piece's page is decided here too
 * (purchase(), and each print's `canBuy`).
 *
 * Every image address comes from PhotoPublisher::url(), or
 * PhotoPublisher::thumbnailUrl() for an authored thumbnail; a picture it
 * gives no address for is not shown. Every list asks thumbnail() for a
 * piece's picture ("her authored thumbnail, or the cover"); the artwork
 * page and the share image only ever show whole photographs. A page's main text, pictures and
 * all, comes from PageBodyRenderer::forSite(), which asks the same.
 */
final class PublicPresenter
{
    public const NOTE_PROMPT = 'Anything you would like Cornelia to know? (optional)';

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
    public function image(Photograph $photo, Artwork|Series $piece): ?ImageView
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
        // Her working label stays in the studio (D-241): only the caption
        // she wrote for visitors, if any, leaves with the photograph.
        $caption = trim((string) $photo->caption);
        $alt = trim((string) $photo->alt_text);

        return new ImageView(
            src: $default['url'],
            srcSet: implode(', ', array_map(fn (array $c) => $c['url'].' '.$c['width'].'w', $byWidth)),
            width: $largest['width'],
            height: $largest['height'],
            alt: $alt !== '' ? $alt : ($caption !== '' ? "{$piece->title}, {$caption}" : $piece->title),
            caption: $caption !== '' ? $caption : null,
            fullSrc: $largest['url'],
        );
    }

    /**
     * The views of the piece's page: its public photographs, whole, in the
     * order PieceMedia gives (her order).
     *
     * @return list<ImageView>
     */
    public function images(Artwork|Series $piece): array
    {
        return $this->views(PieceMedia::of($piece, $this->publisher)->viewer(), $piece);
    }

    /**
     * Which of the piece's views (images()) a link to one photograph asks
     * for, by its place; null for the usual first one.
     */
    public function viewNamed(Artwork $piece, mixed $key): ?int
    {
        $shown = array_values(array_filter(
            PieceMedia::of($piece, $this->publisher)->viewer(),
            fn (Photograph $photo): bool => $this->image($photo, $piece) !== null,
        ));

        return PhotoLink::find($key, $shown) ?: null;
    }

    /**
     * The two faces of a piece for "Turn it over": the photographs she
     * chose as its front and its reverse in the studio (D-297). Her
     * working labels play no part (D-241). Null unless both are among the
     * photographs the piece's page shows.
     *
     * Each with the link that opens the piece's page at that photograph
     * (PhotoLink).
     *
     * @return array{front: array{image: ImageView, href: string}, reverse: array{image: ImageView, href: string}}|null
     */
    public function faces(Artwork $piece): ?array
    {
        $photos = PieceMedia::of($piece, $this->publisher)->viewer();
        $showing = fn (PhotoFace $face): ?Photograph => array_values(array_filter($photos, fn (Photograph $photo) => $photo->face === $face))[0] ?? null;
        $front = $showing(PhotoFace::Front);
        $reverse = $showing(PhotoFace::Reverse);

        if ($reverse === null || $front === null) {
            return null;
        }

        $frontImage = $this->image($front, $piece);
        $reverseImage = $this->image($reverse, $piece);

        if ($frontImage === null || $reverseImage === null) {
            return null;
        }

        return [
            'front' => ['image' => $frontImage, 'href' => PhotoLink::href($piece, $front)],
            'reverse' => ['image' => $reverseImage, 'href' => PhotoLink::href($piece, $reverse)],
        ];
    }

    /**
     * The one picture that stands for the piece where a single picture is
     * shown whole (PieceMedia::cover()).
     */
    public function cover(Artwork|Series $piece): ?ImageView
    {
        $cover = PieceMedia::of($piece, $this->publisher)->cover();

        return $cover !== null ? $this->image($cover, $piece) : null;
    }

    /**
     * The picture that stands for a piece in a list: her authored
     * thumbnail when it is active (PieceMedia::thumbnail()), a part of one
     * photograph, with `authored` true and her mask if she chose one;
     * otherwise the cover, whole, exactly as before there were thumbnails.
     * The one entry point for every list: the gallery, the home page's
     * sections, related pieces.
     */
    public function thumbnail(Artwork|Series $piece): ?ImageView
    {
        $media = PieceMedia::of($piece, $this->publisher);
        $authored = $media->thumbnail();
        $image = $authored !== null ? $this->authoredImage($authored, $piece) : null;

        if ($image !== null) {
            return $image;
        }

        $first = $media->tile()[0] ?? null;

        return $first !== null ? $this->image($first, $piece) : null;
    }

    /**
     * An authored thumbnail as an image: the sizes that were made, at the
     * addresses PhotoPublisher gives, with the true pixel size of the
     * largest. Described by the words of the photograph it was cut from.
     */
    private function authoredImage(ArtworkThumbnail $thumbnail, Artwork|Series $piece): ?ImageView
    {
        $candidates = [];

        foreach ($thumbnail->renderedSizes() as $name => $size) {
            $url = $this->publisher->thumbnailUrl($thumbnail, $name);

            if ($url !== null) {
                $candidates[] = ['url' => $url, 'width' => $size['width'], 'height' => $size['height']];
            }
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn (array $a, array $b) => $a['width'] <=> $b['width']);
        $byWidth = [];

        foreach ($candidates as $candidate) {
            $byWidth[$candidate['width']] ??= $candidate;
        }

        $largest = end($candidates);
        $default = $candidates[intdiv(count($candidates), 2)];
        $source = $piece->photographs->firstWhere('id', $thumbnail->renderedPhotographId());
        $alt = trim((string) $source?->alt_text);

        return new ImageView(
            src: $default['url'],
            srcSet: implode(', ', array_map(fn (array $c) => $c['url'].' '.$c['width'].'w', $byWidth)),
            width: $largest['width'],
            height: $largest['height'],
            alt: $alt !== '' ? $alt : $piece->title,
            authored: true,
            mask: $thumbnail->knownMask(),
        );
    }

    /**
     * @param  list<Photograph>  $photos
     * @return list<ImageView>
     */
    private function views(array $photos, Artwork|Series $piece): array
    {
        $images = [];

        foreach ($photos as $photo) {
            if (($image = $this->image($photo, $piece)) !== null) {
                $images[] = $image;
            }
        }

        return $images;
    }

    /**
     * The picture a link to the site is previewed with (Open Graph): one
     * published size of the first of the piece's page's photographs
     * (PieceMedia::viewer()), at the address PhotoPublisher serves it from,
     * with that size's true width and height. Never cropped or made again for the purpose. The middle
     * size (up to 1200 pixels) when it exists, since previews are small;
     * else the largest there is.
     */
    public function shareImage(Artwork|Series $piece): ?ShareImage
    {
        foreach (PieceMedia::of($piece, $this->publisher)->viewer() as $photo) {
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

    /**
     * A piece in a list. Its picture is her authored thumbnail when there
     * is one, else the first of the tile's whole photographs
     * (PieceMedia::tile()). With `$photos`, the tile's other photographs go
     * with it, for cycling through inside the tile: only the gallery asks,
     * so no other list carries addresses it does not use. A tile never
     * carries the thumbnail's source as well as the thumbnail.
     *
     * @param  array<int, int>|null  $reserved  What is held or taken of the piece's print sizes (PrintStock::reservedFor()), when the caller has read it for many pieces at once.
     */
    public function card(Artwork $piece, ?array $reserved = null, bool $photos = false): ?PieceCard
    {
        $media = PieceMedia::of($piece, $this->publisher);
        $authored = $media->thumbnail();
        $first = $authored !== null ? $this->authoredImage($authored, $piece) : null;
        $tile = $this->views($media->tile(), $piece);
        $first ??= array_shift($tile);

        if ($first === null || $piece->slug === null) {
            return null;
        }

        return new PieceCard(
            slug: $piece->slug,
            href: self::pieceHref($piece->slug),
            title: $piece->title,
            image: $first,
            medium: self::text($piece->medium),
            year: self::text($piece->year),
            original: $this->originalFlag($piece),
            print: $this->printFlag($piece, $reserved),
            summary: self::text($piece->summary),
            photos: $photos && $tile !== [] ? array_map(TilePhoto::of(...), $tile) : null,
        );
    }

    /**
     * What a list says about buying the original, by the piece's own rules
     * (Artwork::isOriginalOnOffer(), isOriginalSold()): nothing of a piece
     * that is shown only or not for sale.
     */
    public function originalFlag(Artwork $piece): ?OriginalFlag
    {
        if ($piece->isOriginalSold()) {
            return new OriginalFlag('sold');
        }

        if (! $piece->isOriginalOnOffer()) {
            return null;
        }

        return new OriginalFlag(
            state: $piece->availability === Availability::OnHold ? 'on-hold' : 'available',
            price: $this->price($piece),
        );
    }

    /**
     * That prints can be bought, with the lowest price among the sizes on
     * offer (PrintOption::isOnOffer()); only while the shop is on, since
     * nothing can be bought otherwise. Expects `printOptions` loaded.
     *
     * @param  array<int, int>|null  $reserved
     */
    public function printFlag(Artwork $piece, ?array $reserved = null): ?PrintFlag
    {
        if (! self::showsPrices() || $piece->printOptions->isEmpty()) {
            return null;
        }

        $reserved ??= PrintStock::reservedFor(array_values($piece->printOptions->pluck('id')->map(intval(...))->all()));
        $prices = [];

        foreach ($piece->printOptions as $print) {
            if ($print->isOnOffer($reserved)) {
                $prices[] = $print->price_cents;
            }
        }

        if ($prices === []) {
            return null;
        }

        return new PrintFlag((string) self::money(min($prices)), min($prices) !== max($prices) ? true : null);
    }

    /**
     * @param  iterable<Artwork>  $pieces
     * @param  bool  $photos  Each card with its other photographs (card()).
     * @return list<PieceCard>
     */
    public function cards(iterable $pieces, bool $photos = false): array
    {
        $cards = [];
        $printIds = [];

        foreach ($pieces as $piece) {
            foreach ($piece->printOptions as $print) {
                $printIds[] = $print->id;
            }
        }

        // One read for every print size of every piece in the list.
        $reserved = PrintStock::reservedFor($printIds);

        foreach ($pieces as $piece) {
            if (($card = $this->card($piece, $reserved, $photos)) !== null) {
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
            $canBuy = $shop && $print->isOnOffer($reserved);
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
            summary: self::text($piece->summaryForItsPage()),
            description: self::richText($piece->description),
            collection: $collection !== null ? new LinkView($collection->name, GalleryFilters::href($collection->slug, null)) : null,
            subjects: array_values($piece->subjects
                ->map(fn (Subject $subject) => new LinkView($subject->name, GalleryFilters::href(null, $subject->slug)))
                ->all()),
            year: self::text($piece->year),
            medium: self::text($piece->medium),
            support: self::text($piece->support),
            dimensions: self::text($piece->dimensions),
            original: $this->originalFlag($piece),
            printFlag: $this->printFlag($piece, $reserved),
            prints: $prints,
            canBuy: $canBuyOriginal ? true : null,
            cart: $canBuyOriginal || $canBuyPrints ? [
                'href' => route('cart.add', absolute: false),
                'quantityMax' => Cart::maxQuantity(),
            ] : null,
        );
    }

    // Made to order ---------------------------------------------------------

    /**
     * A series' published photographs for one style: the style's own
     * first, in the style's order (its first is the main picture), then
     * every other, in her order, so all can still be looked at (D-173).
     * With no style, her order as it is.
     *
     * @return list<ImageView>
     */
    public function seriesImages(Series $series, ?SeriesStyle $style = null): array
    {
        $photos = $series->photographs;

        if ($style !== null) {
            $first = array_flip(array_values($style->photographs->pluck('id')->all()));
            $photos = $photos->sortBy(fn (Photograph $photo, int $index): array => isset($first[$photo->id]) ? [0, $first[$photo->id]] : [1, $index])->values();
        }

        $images = [];

        foreach ($photos as $photo) {
            if (($image = $this->image($photo, $series)) !== null) {
                $images[] = $image;
            }
        }

        return $images;
    }

    /**
     * How a series' page names each of its offered styles in its address:
     * the style's name as an address would write it ("Highland cow" is
     * `highland-cow`). Two names that come out the same, or one with
     * nothing an address can carry, take their place in the order instead
     * (`style-2`). Never a record's number.
     *
     * @return array<int, string> Style id => key.
     */
    public function styleKeys(Series $series): array
    {
        $keys = [];

        foreach ($series->styles->values() as $index => $style) {
            $key = mb_substr(Str::slug($style->label), 0, 60);

            if ($key === '' || in_array($key, $keys, true)) {
                $key = 'style-'.($index + 1);
            }

            $keys[$style->id] = $key;
        }

        return $keys;
    }

    public function styleKey(Series $series, SeriesStyle $style): ?string
    {
        return $this->styleKeys($series)[$style->id] ?? null;
    }

    /** The offered style a key names, if any. */
    public function styleByKey(Series $series, mixed $key): ?SeriesStyle
    {
        $id = is_string($key) && $key !== '' ? array_search($key, $this->styleKeys($series), true) : false;

        return $id === false ? null : $series->styles->firstWhere('id', $id);
    }

    /**
     * A series in the list of them. Its picture is the first of its
     * public photographs, as on its own page with no style chosen. With
     * `$photos`, the others go with it, in the same order (hers), for
     * cycling through inside the tile (PieceMedia::tile(); a series has no
     * authored thumbnail): every photograph its page shows, whichever
     * style it shows, since the list chooses no style. Which photograph
     * shows which style stays the page's own (seriesImages()).
     */
    public function seriesCard(Series $series, bool $photos = false): ?SeriesCard
    {
        $tile = $this->views(PieceMedia::of($series, $this->publisher)->tile(), $series);
        $first = array_shift($tile);

        if ($first === null || $series->slug === null) {
            return null;
        }

        return new SeriesCard(
            slug: $series->slug,
            href: self::seriesHref($series->slug),
            title: $series->title,
            image: $first,
            summary: self::text($series->summary),
            price: $this->seriesPrice($series, null),
            photos: $photos && $tile !== [] ? array_map(TilePhoto::of(...), $tile) : null,
            // Only while the shop is on, as the price is: with it off
            // nothing is bought either way, so there is nothing to tell apart.
            byRequest: self::showsPrices() && ! $series->isOrderedDirectly() ? true : null,
        );
    }

    /**
     * @param  SeriesStyle|null  $chosen  The style the address names, when it is one that is offered.
     */
    public function seriesDetail(Series $series, ?SeriesStyle $chosen = null): SeriesDetail
    {
        $slug = (string) $series->slug;
        $keys = $this->styleKeys($series);
        $direct = $series->isOrderedDirectly();
        $shop = self::showsPrices();
        $differ = $series->styles->contains(fn (SeriesStyle $style): bool => $style->price_adjustment_cents !== 0);
        // A piece can be put in a cart: the shop is on, the series is
        // bought directly, and it has a price to charge.
        $canBuy = $shop && $direct && ($series->styles->isEmpty()
            ? SeriesOffer::cents($series, null) !== null
            : $series->styles->contains(fn (SeriesStyle $style): bool => SeriesOffer::cents($series, $style) !== null));

        return new SeriesDetail(
            slug: $slug,
            title: $series->title,
            views: $this->seriesImages($series, $chosen),
            styles: array_values($series->styles->map(fn (SeriesStyle $style): StyleChoice => new StyleChoice(
                value: $keys[$style->id],
                label: trim($style->label),
                href: self::seriesHref($slug, $keys[$style->id]),
                chosen: $chosen !== null && $chosen->id === $style->id ? true : null,
                price: $shop && $direct && $differ ? self::money(SeriesOffer::cents($series, $style)) : null,
            ))->all()),
            href: self::seriesHref($slug),
            style: $chosen !== null ? $keys[$chosen->id] : null,
            summary: self::text($series->summary),
            description: self::richText($series->description),
            leadTime: self::text($series->lead_time),
            price: $this->seriesPrice($series, $chosen),
            cart: $canBuy ? array_filter([
                'href' => route('cart.add', absolute: false),
                'quantityMax' => SeriesOffer::maxQuantity(),
                'note' => $series->accepts_notes ? ['prompt' => self::notePrompt($series), 'max' => CustomerNotes::MAX] : null,
            ], fn (mixed $value): bool => $value !== null) : null,
            byRequest: $direct ? null : true,
        );
    }

    /**
     * A series' price as its page and card write it, exactly while the
     * shop is on (D-184): of the chosen style; with none chosen, the
     * lowest, as "From $85" when its styles differ. A series made by
     * request shows its price as where prices start, when she gave one.
     */
    private function seriesPrice(Series $series, ?SeriesStyle $chosen): ?string
    {
        if (! self::showsPrices() || $series->base_price_cents === null) {
            return null;
        }

        if ($chosen !== null && $series->isOrderedDirectly()) {
            return self::money(SeriesOffer::cents($series, $chosen));
        }

        $prices = $series->styles->isEmpty()
            ? [SeriesOffer::cents($series, null)]
            : $series->styles->map(fn (SeriesStyle $style): ?int => SeriesOffer::cents($series, $style))->all();
        $prices = array_values(array_filter($prices, fn (?int $cents): bool => $cents !== null));

        if ($prices === []) {
            return null;
        }

        $from = min($prices) !== max($prices) || ! $series->isOrderedDirectly();

        return ($from ? 'From ' : '').self::money(min($prices));
    }

    /** The words above the note's box: hers, or the site's own. */
    public static function notePrompt(Series $series): string
    {
        $prompt = trim((string) $series->note_prompt);

        return $prompt !== '' ? $prompt : self::NOTE_PROMPT;
    }

    public static function seriesHref(string $slug, ?string $style = null): string
    {
        return route('made-to-order.show', array_filter(['slug' => $slug, 'style' => $style]), absolute: false);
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
