<?php

namespace App\Catalog\Archive;

/**
 * One row of the archive's photo ledger: one image file, as the ledger
 * states it. The pixel size and checksum are the ledger's own record, to be
 * checked against the file before it is used.
 */
final readonly class ArchivePhoto
{
    public const PRODUCTION_READY = 'Production-Ready';

    public const NEEDS_REFINEMENT = 'Needs-Refinement';

    public const SOURCE_MASTERS = 'Source-Masters';

    public function __construct(
        /** The permanent identifier, such as IMG-0001. */
        public string $id,
        public string $fileId,
        /** Where the file is now, relative to the archive's root, with forward slashes. */
        public string $path,
        public int $bytes,
        /** Lower case, without the dot. */
        public string $extension,
        /** Lower-case hexadecimal SHA-256, or '' when the ledger has none. */
        public string $sha256,
        public int $width,
        public int $height,
        public string $classification,
        /** The view as the cataloguer named it: free text. */
        public string $view,
        public string $replacementPhotoId,
        public string $reviewStatus,
    ) {}

    /** Approved for the web. */
    public function isProductionReady(): bool
    {
        return $this->classification === self::PRODUCTION_READY;
    }

    /** The best available photograph of its view, though it wants editing or reshooting. */
    public function needsRefinement(): bool
    {
        return $this->classification === self::NEEDS_REFINEMENT;
    }

    /** A full-resolution camera original. */
    public function isSourceMaster(): bool
    {
        return $this->classification === self::SOURCE_MASTERS;
    }

    /** An exact duplicate, or a superseded or poor shot, kept only for the record. */
    public function isArchived(): bool
    {
        return str_starts_with($this->classification, 'Archive');
    }

    /** A signature or reference photograph, not a picture of a piece. */
    public function isSupportingAsset(): bool
    {
        return str_starts_with($this->classification, 'Supporting-Assets');
    }

    /** One of the two classes of photograph meant to be shown. */
    public function isDisplayCandidate(): bool
    {
        return $this->isProductionReady() || $this->needsRefinement();
    }
}
