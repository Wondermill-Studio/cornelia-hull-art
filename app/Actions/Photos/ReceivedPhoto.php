<?php

namespace App\Actions\Photos;

use App\Models\Photograph;
use Illuminate\Database\Eloquent\Collection;

/**
 * What ReceivePhoto did: the photograph, any others of the same piece that
 * are the same file, and whether this was a retry of an upload already
 * received.
 */
final readonly class ReceivedPhoto
{
    /**
     * @param  Collection<int, Photograph>  $duplicates
     */
    public function __construct(
        public Photograph $photo,
        public Collection $duplicates,
        public bool $replayed,
    ) {}
}
