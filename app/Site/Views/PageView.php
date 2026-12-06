<?php

namespace App\Site\Views;

/**
 * A published page (About, Contact, or one of her own) as the site shows
 * it.
 */
final class PageView extends View
{
    public function __construct(
        public readonly string $slug,
        public readonly string $title,
        public readonly ?string $intro = null,
        /** Rich text, cleaned when it was stored (App\Casts\CleanRichText). */
        public readonly ?string $body = null,
    ) {}
}
