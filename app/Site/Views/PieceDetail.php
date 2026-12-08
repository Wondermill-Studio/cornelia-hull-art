<?php

namespace App\Site\Views;

/**
 * Everything the artwork page shows about one piece, as last published.
 * Details she has not recorded are left out.
 */
final class PieceDetail extends View
{
    /**
     * @param  list<ImageView>  $views  Its published photographs, in her order; the first is the cover.
     * @param  list<LinkView>  $subjects
     * @param  list<PrintView>  $prints
     */
    public function __construct(
        public readonly string $slug,
        public readonly string $title,
        public readonly array $views,
        /** In words: Available, On hold, Sold or Not for sale. */
        public readonly string $availability,
        /** available, on-hold or sold, for the badge; none when not for sale. */
        public readonly ?string $status = null,
        public readonly ?string $summary = null,
        /** Rich text, cleaned when stored (App\Casts\CleanRichText) and again when shown. */
        public readonly ?string $description = null,
        public readonly ?LinkView $collection = null,
        public readonly array $subjects = [],
        public readonly ?string $year = null,
        public readonly ?string $medium = null,
        public readonly ?string $support = null,
        public readonly ?string $dimensions = null,
        /** Formatted, and only when the shop is on and the piece is offered at a set price. */
        public readonly ?string $price = null,
        public readonly array $prints = [],
        /** True when the original can be put in a cart now; left out otherwise. */
        public readonly ?bool $canBuy = null,
        /**
         * Where "Add to cart" posts and the most of one print that may be
         * asked for; only when something of the piece can be bought.
         *
         * @var array{href: string, quantityMax: int}|null
         */
        public readonly ?array $cart = null,
    ) {}
}
