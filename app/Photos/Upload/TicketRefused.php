<?php

namespace App\Photos\Upload;

use RuntimeException;

/**
 * An upload ticket that cannot be used. `reason` is a key of
 * lang/en/photos.php's `refused`: ticket, not_allowed or owner_gone.
 */
final class TicketRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The upload ticket was refused ({$reason}).");
    }
}
