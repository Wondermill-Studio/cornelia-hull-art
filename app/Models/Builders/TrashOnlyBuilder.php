<?php

namespace App\Models\Builders;

use App\Models\Exceptions\PermanentDeletionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The query builder of the models that are trashed, never deleted
 * (TrashesNeverDeletes, D-064). Every way the Eloquent builder offers to
 * delete rows for good is refused: forceDelete(); delete() on a builder
 * that would delete rather than trash (one made without the soft-delete
 * scope, such as newModelQuery()); and truncate(). delete() on any other
 * builder, withTrashed() and onlyTrashed() included, trashes the rows, as
 * Laravel's soft-delete scope makes it.
 *
 * The underlying query builder (toBase(), getQuery(), DB::table()) and raw
 * SQL are not Eloquent and are not covered; nothing in the application
 * deletes these rows that way, and the database's RESTRICT keys still refuse
 * to remove a listing that has anything attached.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class TrashOnlyBuilder extends Builder
{
    public function forceDelete(): never
    {
        throw PermanentDeletionException::forQuery($this->getModel());
    }

    /**
     * Trashes the rows; refused where Laravel would delete them.
     */
    public function delete(): mixed
    {
        // Unset unless the soft-delete scope registered how to trash.
        if (! isset($this->onDelete)) { // @phpstan-ignore isset.property
            throw PermanentDeletionException::forQuery($this->getModel());
        }

        return parent::delete();
    }

    public function truncate(): never
    {
        throw PermanentDeletionException::forQuery($this->getModel());
    }
}
