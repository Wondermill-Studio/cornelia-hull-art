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
        /**
         * The main text as blocks of text and pictures, from
         * App\Pages\PageBodyRenderer::forSite() only: its pictures are those
         * PhotoPublisher publishes, each by its public address.
         *
         * @var list<array<string, mixed>>|null
         */
        public readonly ?array $body = null,
    ) {}
}
