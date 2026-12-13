<?php

namespace App\Site\Views;

/**
 * One published photograph of a piece, as the page's <img> needs it
 * (resources/js/types/site.ts, ArtworkImageData). Every address is one
 * PhotoPublisher published; `width` and `height` are the true pixel size
 * of the largest published size, so the image is never shown larger than
 * it is and its shape is reserved before it loads.
 *
 * In a list the same fields may describe the piece's authored thumbnail
 * instead (PublicPresenter::thumbnail()): then `authored` is true and
 * `mask` may name a shape. The artwork page never receives one.
 */
final class ImageView extends View
{
    public function __construct(
        public readonly string $src,
        public readonly string $srcSet,
        public readonly int $width,
        public readonly int $height,
        public readonly string $alt,
        /**
         * Her caption for this photograph, when she wrote one: the only
         * words of a photograph's shown beside it. Her working label is
         * never sent to a public page (D-241).
         */
        public readonly ?string $caption = null,
        /** The largest published size, for zooming in. */
        public readonly ?string $fullSrc = null,
        /** True of an authored thumbnail: a part of a photograph she chose, for lists only. Left out of a whole photograph. */
        public readonly ?bool $authored = null,
        /**
         * The shape she chose to show an authored thumbnail through (App\Photos\Thumbnails\ThumbnailMask); none otherwise.
         *
         * @var array{type: string}|null
         */
        public readonly ?array $mask = null,
    ) {}

    /** The same image as a decoration beside a link that already names it. */
    public function decorative(): self
    {
        return new self($this->src, $this->srcSet, $this->width, $this->height, '', $this->caption, $this->fullSrc, $this->authored, $this->mask);
    }
}
