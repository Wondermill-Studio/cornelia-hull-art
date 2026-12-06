<?php

namespace App\Site\Views;

/**
 * A print offered of a piece. Only active prints are listed.
 */
final class PrintView extends View
{
    public function __construct(
        public readonly string $label,
        /** Formatted, and only when prices are shown. */
        public readonly ?string $price = null,
        /** True when its stock has run out; left out otherwise. */
        public readonly ?bool $soldOut = null,
    ) {}
}
