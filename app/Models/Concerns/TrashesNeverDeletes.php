<?php

namespace App\Models\Concerns;

use App\Models\Exceptions\PermanentDeletionException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Soft deletes, and no way round them: a listing or page can be trashed and
 * restored but never destroyed through the model (D-064). Use this instead of
 * SoftDeletes, not alongside it.
 *
 * This guards the model only. A query that bypasses Eloquent (raw SQL, or a
 * query-builder delete) is not intercepted here; the database's RESTRICT keys
 * still refuse to remove a listing that has anything attached.
 *
 * @mixin Model
 */
trait TrashesNeverDeletes
{
    use SoftDeletes;

    /**
     * Also what forceDeleteQuietly() calls.
     */
    public function forceDelete(): never
    {
        throw PermanentDeletionException::for($this);
    }
}
