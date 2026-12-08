<?php

namespace App\Demo;

use App\Catalog\Archive\ArchivePhoto;

/**
 * One photograph `demo:catalog` means to bring for a piece: the ledger's
 * row, and the label inferred from its view name.
 */
final readonly class ArchivePhotoPlan
{
    public function __construct(
        public ArchivePhoto $photo,
        public ?string $label,
    ) {}
}
