<?php

namespace App\Catalog\Archive;

/**
 * What PhotoFileCheck found in a file it accepted.
 */
final readonly class CheckedPhotoFile
{
    public function __construct(
        public string $path,
        /** jpeg, png or webp, from the file's leading bytes. */
        public string $kind,
        public string $mimeType,
        /** The extension the stored source gets: jpg, png or webp. */
        public string $extension,
        public int $bytes,
        public string $sha256,
        /** Pixel size once the orientation flag is applied. */
        public int $width,
        public int $height,
    ) {}
}
