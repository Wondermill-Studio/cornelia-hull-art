<?php

namespace App\Photos\Upload;

/**
 * A photograph's pixel size and orientation flag, read from its header
 * without decoding the image, so that a file beyond the pixel limit is
 * refused before anything decodes it in full (plan section 6).
 */
final readonly class ImageHeader
{
    public function __construct(
        /** As stored in the file, before the orientation flag. */
        public int $storedWidth,
        public int $storedHeight,
        /** The EXIF orientation flag, 1 to 8; anything else counts as 1. */
        public int $orientation,
    ) {}

    /**
     * Null when the header cannot be read.
     */
    public static function read(string $path, string $kind): ?self
    {
        $size = @getimagesize($path);

        if (! is_array($size) || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        $expected = match ($kind) {
            FileSniffer::JPEG => IMAGETYPE_JPEG,
            FileSniffer::PNG => IMAGETYPE_PNG,
            FileSniffer::WEBP => IMAGETYPE_WEBP,
            default => null,
        };

        if ($size[2] !== $expected) {
            return null;
        }

        return new self($size[0], $size[1], $kind === FileSniffer::JPEG ? self::jpegOrientation($path) : 1);
    }

    /** Width once the orientation flag is applied. */
    public function width(): int
    {
        return $this->turnsSideways() ? $this->storedHeight : $this->storedWidth;
    }

    public function height(): int
    {
        return $this->turnsSideways() ? $this->storedWidth : $this->storedHeight;
    }

    public function pixels(): int
    {
        return $this->storedWidth * $this->storedHeight;
    }

    public function longestSide(): int
    {
        return max($this->storedWidth, $this->storedHeight);
    }

    private function turnsSideways(): bool
    {
        return in_array($this->orientation, [5, 6, 7, 8], true);
    }

    /**
     * Reads only the EXIF block. An invalid or missing flag is "normal" (1).
     */
    private static function jpegOrientation(string $path): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($path, 'IFD0');
        $orientation = is_array($exif) ? ($exif['Orientation'] ?? 1) : 1;

        return is_int($orientation) && $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }
}
