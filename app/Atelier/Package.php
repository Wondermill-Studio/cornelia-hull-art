<?php

namespace App\Atelier;

use App\Catalog\Archive\CheckedPhotoFile;

/**
 * A package of the format `atelier-catalog-sync`, version 1, that passed
 * every check PackageReader makes of the package alone.
 */
final readonly class Package
{
    /**
     * @param  list<PackagePiece>  $pieces  In catalog order.
     * @param  array<string, CheckedPhotoFile>  $files  Each different photo file, by its fingerprint.
     */
    public function __construct(
        public string $id,
        /** UTC, `YYYY-MM-DDTHH:MM:SSZ`; such times sort as text. */
        public string $madeAt,
        public bool $practice,
        /** `catalog.json` exactly as it was read, to be kept. */
        public string $catalogJson,
        public string $catalogSha256,
        public array $pieces,
        public array $files,
    ) {}

    public function photoCount(): int
    {
        return array_sum(array_map(fn (PackagePiece $piece): int => count($piece->photos), $this->pieces));
    }
}
