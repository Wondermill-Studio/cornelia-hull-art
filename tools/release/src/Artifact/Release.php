<?php

declare(strict_types=1);

namespace Release\Artifact;

use Release\Core\Manifest;

/** A release archive written to disk. */
final readonly class Release
{
    public function __construct(
        public string $archive,
        public string $sha256,
        public int $size,
        public Manifest $manifest,
    ) {}
}
