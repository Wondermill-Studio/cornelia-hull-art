<?php

namespace App\Site\Views;

/**
 * A labelled link: navigation, breadcrumbs, a piece's collection and
 * subjects.
 *
 * `count` is only on the link to the cart: how many things it holds, so
 * that a narrow header can show the link as an icon with that number.
 */
final class LinkView extends View
{
    public function __construct(
        public readonly string $label,
        public readonly string $href,
        public readonly ?int $count = null,
    ) {}
}
