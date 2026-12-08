<?php

namespace App\Actions\Photos;

use RuntimeException;

/**
 * A photo action that cannot be done as asked. Nothing was changed.
 * `reason` is a key of lang/en/photos.php's `refusals`.
 */
final class PhotoActionRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct((string) __('photos.refusals.'.$reason));
    }
}
