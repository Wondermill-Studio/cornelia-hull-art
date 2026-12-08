<?php

namespace App\Shop\MadeToOrder;

use App\Models\Series;
use App\Models\SeriesStyle;
use App\Shop\Checkout\ChangeKind;
use App\Site\PublicCatalog;

/**
 * What a made-to-order series offers at this moment, and on what terms a
 * piece from it can be bought directly (plan section 9, "A series ordered
 * directly"). The one place that decides it, for the series' page, for
 * "Add to cart", for the cart each time it is shown, and for checkout
 * when it starts (App\Shop\Checkout\StartCheckout), so the four cannot
 * disagree.
 *
 * Read through the publication boundary (App\Site\PublicCatalog): a
 * series that is not public offers nothing. Nothing is believed from the
 * visitor but which series and which style: the price is the series'
 * price and what the style adds to or takes off it.
 *
 * Something made to order has no stock and is no single piece: nothing is
 * held for it, so nothing here is locked. A change in the studio between
 * this reading and the order being written is as if the order had been
 * placed a moment earlier.
 */
final readonly class SeriesOffer
{
    private function __construct(
        public Series $series,
        public ?SeriesStyle $style,
        public int $unitCents,
    ) {}

    /**
     * The terms of one piece from a series in a style, or which thing
     * stands in the way.
     */
    public static function read(PublicCatalog $catalog, int $seriesId, ?int $styleId): self|ChangeKind
    {
        $series = $catalog->seriesById($seriesId);

        return $series === null ? ChangeKind::Unavailable : self::of($series, $styleId);
    }

    /**
     * @param  Series  $series  A public series, with its offered styles loaded (PublicCatalog).
     */
    public static function of(Series $series, ?int $styleId): self|ChangeKind
    {
        if (! $series->isOrderedDirectly()) {
            return ChangeKind::NeedsApproval;
        }

        $style = null;

        if ($series->styles->isNotEmpty() || $styleId !== null) {
            $style = $styleId !== null ? $series->styles->firstWhere('id', $styleId) : null;

            if ($style === null) {
                return ChangeKind::StyleUnavailable;
            }
        }

        $cents = self::cents($series, $style);

        return $cents === null ? ChangeKind::Unavailable : new self($series, $style, $cents);
    }

    /**
     * The price of one, in cents: the series' price and what the style
     * adds to or takes off it. Null when there is none to charge.
     */
    public static function cents(Series $series, ?SeriesStyle $style): ?int
    {
        if ($series->base_price_cents === null) {
            return null;
        }

        $cents = $series->base_price_cents + ($style !== null ? $style->price_adjustment_cents : 0);

        return $cents >= 1 ? $cents : null;
    }

    /** What the order's line is called. */
    public function title(): string
    {
        return $this->series->title;
    }

    /** "Made to order, Pig": the line under the title, as the order keeps it. */
    public function description(): string
    {
        return self::describe($this->style?->label);
    }

    public static function describe(?string $style): string
    {
        $style = trim((string) $style);

        return $style === '' ? 'Made to order' : 'Made to order, '.$style;
    }

    /**
     * What was chosen and what was said about it, as the order keeps it:
     * its own copy, which nothing later changes.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return array_filter([
            'style' => $this->style !== null ? trim($this->style->label) : null,
            'lead_time' => trim((string) $this->series->lead_time) !== '' ? trim((string) $this->series->lead_time) : null,
        ], fn (?string $value): bool => $value !== null && $value !== '');
    }

    /**
     * Why this note cannot go with a piece from this series, as the kind
     * of change it is, or null when it can.
     */
    public function noteProblem(?string $note): ?ChangeKind
    {
        if ($note === null || $note === '') {
            return null;
        }

        if (! $this->series->accepts_notes) {
            return ChangeKind::NoteNotOffered;
        }

        return CustomerNotes::problem($note) !== null ? ChangeKind::NoteRefused : null;
    }

    public static function maxQuantity(): int
    {
        return max(1, min((int) config('shop.made_to_order.max_quantity', 5), (int) config('shop.cart.max_quantity', 20)));
    }
}
