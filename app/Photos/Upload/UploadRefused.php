<?php

namespace App\Photos\Upload;

use RuntimeException;

/**
 * A photograph that is not accepted, with the message she reads. `reason`
 * is a key of lang/en/photos.php's `refused`.
 */
final class UploadRefused extends RuntimeException
{
    /**
     * @param  array<string, string|int>  $replace
     */
    public function __construct(
        public readonly string $reason,
        public readonly int $status = 422,
        array $replace = [],
    ) {
        parent::__construct((string) __('photos.refused.'.$reason, $replace));
    }
}
