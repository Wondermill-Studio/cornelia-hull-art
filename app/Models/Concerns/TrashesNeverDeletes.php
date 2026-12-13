<?php

namespace App\Models\Concerns;

use App\Models\Builders\TrashOnlyBuilder;
use App\Models\Exceptions\PermanentDeletionException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;

/**
 * Soft deletes, and no way round them: a listing, page or photograph can be
 * trashed and restored but never destroyed through Eloquent (D-064): not
 * through the model (forceDelete(), forceDeleteQuietly(), forceDestroy()),
 * nor through its query builder (TrashOnlyBuilder: forceDelete(), a delete()
 * that would not trash, truncate()). Use this instead of SoftDeletes, not
 * alongside it.
 *
 * A query that bypasses Eloquent (raw SQL, or the underlying query builder)
 * is not intercepted; the database's RESTRICT keys still refuse to remove a
 * listing that has anything attached.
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

    /**
     * @param  Builder  $query
     * @return TrashOnlyBuilder<static>
     */
    public function newEloquentBuilder($query): TrashOnlyBuilder
    {
        /** @var TrashOnlyBuilder<static> $builder */
        $builder = new TrashOnlyBuilder($query);

        return $builder;
    }
}
