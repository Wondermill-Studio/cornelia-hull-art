<?php

namespace App\Site\Views;

/**
 * A labelled link: navigation, breadcrumbs, a piece's collection and
 * subjects.
 */
final class LinkView extends View
{
    public function __construct(
        public readonly string $label,
        public readonly string $href,
    ) {}
}
