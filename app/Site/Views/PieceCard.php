<?php

namespace App\Site\Views;

/**
 * A piece in a list (the gallery, the home page, related pieces): its
 * picture, its title and what else is known.
 *
 * `image` is the tile's first picture, shown whole; it gives the tile its
 * shape. `photos` are the piece's other photographs, in order, for cycling
 * through inside the tile: sent to the gallery only, and left out when
 * there are none (PublicPresenter::card(), App\Site\PieceMedia).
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
        /** The original: for sale, on hold or sold. None of a piece that is shown only or not for sale. */
        public readonly ?OriginalFlag $original = null,
        /** Prints that can be bought now; none otherwise. */
        public readonly ?PrintFlag $print = null,
        public readonly ?string $summary = null,
        /** @var list<TilePhoto>|null */
        public readonly ?array $photos = null,
    ) {}
}
