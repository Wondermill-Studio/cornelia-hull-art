<?php

namespace App\Models\Exceptions;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * A conditional save found that the record had moved on: someone else saved
 * it since the editor started. Nothing was written.
 */
final class StaleVersionException extends RuntimeException
{
    public function __construct(public readonly Model $model, public readonly int $expectedVersion)
    {
        parent::__construct(sprintf(
            '%s %s was changed somewhere else (expected version %d).',
            class_basename($model),
            (string) $model->getKey(),
            $expectedVersion,
        ));
    }
}
