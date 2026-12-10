<?php

namespace App\Site\Views;

/**
 * That prints of a piece can be bought now, with the lowest price among
 * the sizes on offer. A piece with no print on offer has no flag.
 */
final class PrintFlag extends View
{
    public function __construct(
        /** Formatted: the lowest price among the sizes on offer. */
        public readonly string $price,
        /** True when the sizes on offer differ in price ("from $15"); left out otherwise. */
        public readonly ?bool $from = null,
    ) {}
}
