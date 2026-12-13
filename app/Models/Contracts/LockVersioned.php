<?php

namespace App\Models\Contracts;

use App\Models\Exceptions\StaleVersionException;

/**
 * A record guarded by a `lock_version` and a `last_save_id` column, that the
 * studio's save contract (App\Saving\RecordSaver) can save. Implemented with
 * the HasLockVersion trait.
 *
 * @property int $lock_version
 * @property string|null $last_save_id
 */
interface LockVersioned
{
    /**
     * Save only if the stored version is still $expected.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws StaleVersionException
     */
    public function saveIfVersion(int $expected, array $options = []): bool;
}
