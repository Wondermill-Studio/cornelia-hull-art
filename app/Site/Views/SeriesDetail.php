<?php

namespace App\Site\Views;

/**
 * Everything a made-to-order series' page shows, as last published.
 */
final class SeriesDetail extends View
{
    /**
     * @param  list<ImageView>  $views  Its published photographs: those of the chosen style first, in the style's order, then the others in hers. The first is the main one.
     * @param  list<StyleChoice>  $styles  The styles offered, in her order.
     */
    public function __construct(
        public readonly string $slug,
        public readonly string $title,
        public readonly array $views,
        public readonly array $styles = [],
        /** The page with no style chosen. */
        public readonly ?string $href = null,
        /** The key of the style chosen in the address, when it names one that is offered. */
        public readonly ?string $style = null,
        public readonly ?string $summary = null,
        /** Rich text, cleaned when stored and again when shown. */
        public readonly ?string $description = null,
        /** In her words ("About three weeks"). */
        public readonly ?string $leadTime = null,
        /** Formatted, and only when the shop is on: of the chosen style, or "From $85" while none is chosen and they differ. */
        public readonly ?string $price = null,
        /**
         * Only when a piece can be put in a cart now (the shop is on and
         * the series is bought directly): where the form posts, the most
         * on one line, and the note's words and limit when the series
         * takes one.
         *
         * @var array{href: string, quantityMax: int, note?: array{prompt: string, max: int}}|null
         */
        public readonly ?array $cart = null,
        /** True when Cornelia agrees each piece before it is paid for; left out otherwise. */
        public readonly ?bool $byRequest = null,
    ) {}
}
