<?php

namespace App\Site\Views;

/**
 * One style of a made-to-order series that is offered. `value` is how the
 * page's address names it (`?style=pig`): made from its name, never a
 * record's number.
 */
final class StyleChoice extends View
{
    public function __construct(
        public readonly string $value,
        public readonly string $label,
        /** The series' page with this style chosen. */
        public readonly string $href,
        /** True for the style the page shows now; left out otherwise. */
        public readonly ?bool $chosen = null,
        /** Formatted, and only when the shop is on, the series is bought directly, and the styles differ in price. */
        public readonly ?string $price = null,
    ) {}
}
