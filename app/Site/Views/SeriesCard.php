<?php

namespace App\Site\Views;

/**
 * A made-to-order series in the list of them.
 *
 * `image` is the tile's first picture, the series' first photograph,
 * whole; it gives the tile its shape. `photos` are its other photographs,
 * in her order, for cycling through inside the tile: sent when the list
 * asks, and left out when there are none (PublicPresenter::seriesCard()).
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
        /** @var list<TilePhoto>|null */
        public readonly ?array $photos = null,
    ) {}
}
