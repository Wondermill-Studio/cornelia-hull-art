<?php

namespace App\Catalog\Archive;

/**
 * Which of the site's three collections each of the archive's categories
 * belongs to (docs/catalog-assessment.md, "Categories").
 *
 * This mapping is the steward's inference, not the owner's decision: it is
 * to be confirmed before the Phase 6 import. A category that is not listed
 * maps to nothing and is reported, never guessed.
 */
final class CollectionMap
{
    /**
     * Ledger category, in lower case, to the collection's slug.
     *
     * @var array<string, string>
     */
    private const MAP = [
        'scenic rock' => 'stones',
        'animal rock' => 'stones',
        'miniature painted stone' => 'stones',
        'scenic object' => 'painted-objects',
        'whimsical object' => 'painted-objects',
        'framed artwork' => 'paintings-and-drawings',
        'landscape artwork' => 'paintings-and-drawings',
        'wildlife artwork' => 'paintings-and-drawings',
        'floral artwork' => 'paintings-and-drawings',
        'figurative artwork' => 'paintings-and-drawings',
    ];

    /** The collection's slug, or null for a category the map does not know. */
    public function collectionFor(string $category): ?string
    {
        return self::MAP[self::key($category)] ?? null;
    }

    private static function key(string $category): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $category)));
    }
}
