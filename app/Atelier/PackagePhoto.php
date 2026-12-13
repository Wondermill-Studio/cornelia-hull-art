<?php

namespace App\Atelier;

/**
 * One photo of a piece in a package, checked and trimmed.
 */
final readonly class PackagePhoto
{
    public function __construct(
        /** Atelier's hidden ID: 32 lowercase hexadecimal digits. */
        public string $id,
        /** IMG-0001: shown by the commands, never used to find a photo. */
        public string $number,
        public string $sha256,
        /** jpg, png or webp. */
        public string $ext,
        public int $bytes,
        public string $altText,
        public ?string $caption,
    ) {}

    /** The file's name in the package's `photos` folder. */
    public function fileName(): string
    {
        return $this->sha256.'.'.$this->ext;
    }
}
