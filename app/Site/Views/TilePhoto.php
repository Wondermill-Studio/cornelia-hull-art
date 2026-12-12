<?php

namespace App\Site\Views;

/**
 * One of a tile's other photographs, for cycling through inside the tile
 * (resources/js/types/public.ts, TilePhoto): an ImageView trimmed to what
 * a tile draws. `width` and `height` are the true pixel size of the
 * largest published size; the page uses their proportion to ask for a
 * file large enough to cover the tile's frame.
 */
final class TilePhoto extends View
{
    public function __construct(
        public readonly string $src,
        public readonly string $srcSet,
        public readonly int $width,
        public readonly int $height,
        public readonly string $alt,
        /** Her caption for it, when she wrote one; never her working label (D-241). */
        public readonly ?string $caption = null,
    ) {}

    public static function of(ImageView $image): self
    {
        return new self($image->src, $image->srcSet, $image->width, $image->height, $image->alt, $image->caption);
    }
}
