<?php

declare(strict_types=1);

namespace Release\Artifact;

use Release\Core\Manifest;

/** What inspecting an archive found. */
final readonly class Inspection
{
    /** @param list<string> $problems */
    public function __construct(
        public ?string $sha256,
        public int $size,
        public ?Manifest $manifest,
        public array $problems,
    ) {}

    public function passed(): bool
    {
        return $this->problems === [] && $this->manifest !== null;
    }
}
