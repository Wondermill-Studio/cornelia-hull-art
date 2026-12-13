<?php

namespace App\Catalog\Archive;

/**
 * One row of the archive's artwork ledger, exactly as the ledger states it:
 * nothing here is inferred. Blank in the ledger means unknown, and stays
 * blank ('' or an empty list).
 */
final readonly class ArchiveArtwork
{
    /**
     * @param  list<string>  $subjectTags
     * @param  list<string>  $paletteTags
     */
    public function __construct(
        /** The permanent identifier, such as ART-0001. */
        public string $id,
        public string $title,
        /** How far the title is settled: confirmed, proposed, existing-unverified. */
        public string $titleStatus,
        public string $titleSource,
        public string $category,
        public string $medium,
        public string $support,
        public array $subjectTags,
        public array $paletteTags,
        public string $dimensions,
        public string $artworkDate,
        /** The photograph the ledger prefers for this piece (IMG-…), or ''. */
        public string $preferredPhotoId,
        public string $identityStatus,
        public string $notes,
    ) {}

    /**
     * The identifier of the piece this row was merged into, when the ledger
     * says it was: a merged row is kept in the ledger but is no longer a
     * piece of its own.
     */
    public function mergedInto(): ?string
    {
        return preg_match('/^merged into (ART-\d+)\b/i', $this->identityStatus, $found) === 1 ? strtoupper($found[1]) : null;
    }

    public function isActive(): bool
    {
        return $this->mergedInto() === null;
    }

    /** Whether the artist has confirmed the title. */
    public function titleIsConfirmed(): bool
    {
        return strtolower($this->titleStatus) === 'confirmed';
    }
}
