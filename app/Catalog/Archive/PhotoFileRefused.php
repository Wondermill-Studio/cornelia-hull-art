<?php

namespace App\Catalog\Archive;

use RuntimeException;

/**
 * A file from the archive that the site would not accept as a photograph.
 * `reason` is one of: missing, too_large, checksum_mismatch, wrong_kind,
 * unreadable, too_many_pixels, too_long.
 */
final class PhotoFileRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The file was not accepted ({$reason}).");
    }
}
