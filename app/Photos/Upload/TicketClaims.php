<?php

namespace App\Photos\Upload;

use App\Models\Contracts\HasPhotographs;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A verified upload ticket: who may send which upload to which piece or page.
 */
final readonly class TicketClaims
{
    public function __construct(
        public User $user,
        public Model&HasPhotographs $owner,
        public string $uploadId,
    ) {}
}
