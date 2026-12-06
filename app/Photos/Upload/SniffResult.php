<?php

namespace App\Photos\Upload;

/**
 * What FileSniffer decided: an accepted kind with its media type, or the
 * kind of refusal (a key of lang/en/photos.php's `refused`).
 */
final readonly class SniffResult
{
    private function __construct(
        public ?string $kind,
        public ?string $mimeType,
        public ?string $refusal,
    ) {}

    public static function accepted(string $kind, string $mimeType): self
    {
        return new self($kind, $mimeType, null);
    }

    public static function refused(string $reason): self
    {
        return new self(null, null, $reason);
    }

    public function isAccepted(): bool
    {
        return $this->kind !== null;
    }
}
