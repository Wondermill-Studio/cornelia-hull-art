<?php

namespace App\Photos\Conversion;

/**
 * What PhotoConverter made: each size's file, written into the directory it
 * was given, with its true pixel size; and the photograph's own size once
 * its orientation flag was applied.
 */
final readonly class ConversionResult
{
    /**
     * @param  array<string, array{path: string, width: int, height: int, bytes: int}>  $sizes
     */
    public function __construct(
        public int $width,
        public int $height,
        public array $sizes,
    ) {}
}
