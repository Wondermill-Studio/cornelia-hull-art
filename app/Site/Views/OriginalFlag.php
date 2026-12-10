<?php

namespace App\Site\Views;

/**
 * What a list or the piece's page says about buying the original: that it
 * is for sale (with its price while the shop is on), held by a buyer for
 * the moment, or sold. A piece that is shown only, or not for sale, has no
 * flag at all.
 */
final class OriginalFlag extends View
{
    public function __construct(
        /** available, on-hold or sold. */
        public readonly string $state,
        /** Formatted; only while the shop is on and the piece is still on offer. */
        public readonly ?string $price = null,
    ) {}
}
