<?php

namespace App\Photos\Conversion;

use RuntimeException;
use Throwable;

/**
 * A photograph could not be decoded or converted. `reason` is a key of
 * lang/en/photos.php's `failed`: unreadable, too_big, missing or other.
 * The library's own message stays in `previous`, for the log only.
 */
final class ConversionFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct("The photograph could not be converted ({$reason}).", 0, $previous);
    }

    /** Whether trying again might succeed. */
    public function isPermanent(): bool
    {
        return $this->reason === 'unreadable' || $this->reason === 'missing';
    }
}
