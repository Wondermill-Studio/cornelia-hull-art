<?php

namespace App\Site\Views;

/**
 * A made-to-order series in the list of them.
 */
final class SeriesCard extends View
{
    public function __construct(
        public readonly string $slug,
        public readonly string $href,
        public readonly string $title,
        public readonly ImageView $image,
        public readonly ?string $summary = null,
        /** Formatted ("$85", or "From $85" when its styles differ in price), and only when the shop is on. */
        public readonly ?string $price = null,
    ) {}
}
