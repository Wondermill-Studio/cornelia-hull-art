<?php

namespace App\Atelier;

/**
 * One piece in a package, checked and trimmed.
 */
final readonly class PackagePiece
{
    /**
     * @param  list<string>  $subjects  The website's slugs.
     * @param  list<PackagePhoto>  $photos  In the order to show them.
     */
    public function __construct(
        /** Atelier's hidden ID: 32 lowercase hexadecimal digits. */
        public string $id,
        /** ART-0001: shown by the commands, never used to find a piece. */
        public string $number,
        public string $title,
        /** The website's slug. */
        public string $collection,
        public array $subjects,
        public ?string $medium,
        public ?string $support,
        public ?string $dimensions,
        public ?string $date,
        public ?string $summary,
        /** Plain text; blank lines part its paragraphs. */
        public ?string $description,
        public array $photos,
    ) {}
}
