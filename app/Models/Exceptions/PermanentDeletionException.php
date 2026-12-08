<?php

namespace App\Models\Exceptions;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Nothing in the application deletes a listing or a page for good (D-064).
 */
final class PermanentDeletionException extends LogicException
{
    public static function for(Model $model): self
    {
        return new self(sprintf(
            '%s %s cannot be permanently deleted. Move it to the trash instead; removal is always recoverable.',
            class_basename($model),
            (string) $model->getKey(),
        ));
    }

    public static function forQuery(Model $model): self
    {
        return new self(sprintf(
            '%s records cannot be permanently deleted. Move them to the trash instead; removal is always recoverable.',
            class_basename($model),
        ));
    }
}
