<?php

namespace App\Site\Views;

/**
 * One published photograph of a piece, as the page's <img> needs it
 * (resources/js/types/site.ts, ArtworkImageData). Every address is one
 * PhotoPublisher published; `width` and `height` are the true pixel size
 * of the largest published size, so the image is never shown larger than
 * it is and its shape is reserved before it loads.
 */
final class ImageView extends View
{
    public function __construct(
        public readonly string $src,
        public readonly string $srcSet,
        public readonly int $width,
        public readonly int $height,
        public readonly string $alt,
        /** The view's name, such as "Front" or "Reverse", when she gave one. */
        public readonly ?string $label = null,
        /** The largest published size, for zooming in. */
        public readonly ?string $fullSrc = null,
    ) {}

    /** The same image as a decoration beside a link that already names it. */
    public function decorative(): self
    {
        return new self($this->src, $this->srcSet, $this->width, $this->height, '', $this->label, $this->fullSrc);
    }
}
