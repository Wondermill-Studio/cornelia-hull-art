<?php

namespace App\Site\Views;

/**
 * One line of the cart as its page shows it. Everything here was read from
 * the database for this view: the cart itself holds only references
 * (App\Shop\Cart\CartLine). `line` is the line's own made-up name, never a
 * record's number.
 */
final class CartLineView extends View
{
    public function __construct(
        public readonly string $line,
        /** original, print or made_to_order. */
        public readonly string $kind,
        public readonly string $title,
        public readonly int $quantity,
        /** The piece's page, while it is on the site. */
        public readonly ?string $href = null,
        public readonly ?ImageView $image = null,
        /** "Original", or the print's size. */
        public readonly ?string $detail = null,
        /** For one, as it is written where amounts are added up: "$120.00". */
        public readonly ?string $unitPrice = null,
        /** For the line. */
        public readonly ?string $total = null,
        /**
         * The most that may be asked for now, on a line whose number can be
         * changed: the limit for one line, or what is left of a print if
         * that is fewer.
         */
        public readonly ?int $quantityMax = null,
        /** Why the line cannot be ordered as it stands, in a sentence. */
        public readonly ?string $problem = null,
        /** The problem is with how many: the page says it at that field. */
        public readonly ?bool $problemAtQuantity = null,
        /** The customer's note on something made to order. Plain text; the page escapes it. */
        public readonly ?string $note = null,
        /**
         * On a made-to-order line whose series takes a note: where a
         * changed note is sent, the words above its box, and the most
         * characters it may have.
         *
         * @var array{href: string, prompt: string, max: int}|null
         */
        public readonly ?array $noteForm = null,
        public readonly ?string $updateHref = null,
        public readonly ?string $removeHref = null,
    ) {}
}
