<?php

namespace App\Site\Views;

/**
 * A piece in a list (the gallery, the home page, related pieces): its
 * cover image, its title and what else is known.
 */
final class PieceCard extends View
{
    public function __construct(
        public readonly string $slug,
        public readonly string $href,
        public readonly string $title,
        public readonly ImageView $image,
        public readonly ?string $medium = null,
        public readonly ?string $year = null,
        /** available, on-hold or sold; a piece not for sale has none. */
        public readonly ?string $status = null,
        /** Formatted, and only when the shop is on and the piece is offered at a set price. */
        public readonly ?string $price = null,
        public readonly ?string $summary = null,
    ) {}
}
