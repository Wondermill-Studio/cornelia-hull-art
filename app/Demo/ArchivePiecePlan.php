<?php

namespace App\Demo;

use App\Catalog\Archive\ArchiveArtwork;

/**
 * One piece `demo:catalog` means to show: the ledger's row, the collection
 * inferred from its category, and its photographs in order, the first the
 * cover.
 */
final readonly class ArchivePiecePlan
{
    /**
     * @param  list<ArchivePhotoPlan>  $photos
     * @param  list<string>  $traits  What makes it worth showing: reverse, ready, wide, tall, multi, small.
     * @param  array<string, int>  $photoSkips  Photographs of the piece that were passed over, by reason.
     */
    public function __construct(
        public ArchiveArtwork $artwork,
        public string $collection,
        public array $photos,
        public array $traits,
        public array $photoSkips,
        /** Whether its only photograph shows several pieces together. */
        public bool $groupOnly,
        /** A demonstration choice, not anything the archive says. */
        public bool $featured = false,
    ) {}

    public function has(string $trait): bool
    {
        return in_array($trait, $this->traits, true);
    }

    public function featured(): self
    {
        return new self($this->artwork, $this->collection, $this->photos, $this->traits, $this->photoSkips, $this->groupOnly, true);
    }
}
