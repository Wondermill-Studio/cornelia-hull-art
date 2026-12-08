<?php

namespace App\Site\Views;

/**
 * The picture a link to a page is previewed with (Open Graph, Twitter
 * card): one published size of a photograph, at its public address, with
 * that size's true width and height.
 */
final class ShareImage extends View
{
    public function __construct(
        public readonly string $url,
        public readonly int $width,
        public readonly int $height,
        public readonly string $alt,
    ) {}
}
