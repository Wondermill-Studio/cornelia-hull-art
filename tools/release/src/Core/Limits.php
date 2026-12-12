<?php

declare(strict_types=1);

namespace Release\Core;

/**
 * How large an archive the reader accepts before it stops.
 *
 * A release of this site is a few tens of megabytes in some tens of
 * thousands of files; the limits leave room for growth while stopping a
 * damaged or hostile archive from filling a disk.
 */
final readonly class Limits
{
    public function __construct(
        public int $maxEntries = 100_000,
        public int $maxBytes = 2 * 1024 ** 3,
        public int $maxFileBytes = 256 * 1024 ** 2,
        public int $maxManifestBytes = 32 * 1024 ** 2,
    ) {}
}
