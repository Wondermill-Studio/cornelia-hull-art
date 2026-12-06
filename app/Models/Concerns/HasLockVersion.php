<?php

namespace App\Models\Concerns;

use App\Models\Exceptions\StaleVersionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Optimistic locking on an unsigned integer `lock_version` column.
 *
 * Every persisted change (a save that writes something, trashing, restoring)
 * adds one to the version, in the same UPDATE that writes the change.
 *
 * saveIfVersion($n) saves only if the stored version is still $n. The check is
 * part of the UPDATE statement (`... where id = ? and lock_version = ?`), so
 * two editors cannot both pass it; the loser gets a StaleVersionException and
 * nothing is written. A plain save() is not guarded.
 *
 * @mixin Model
 */
trait HasLockVersion
{
    private ?int $expectedLockVersion = null;

    public static function bootHasLockVersion(): void
    {
        // Trashing writes with a direct query, not through performUpdate().
        static::softDeleted(function (Model $model): void {
            $model->increment('lock_version');
        });
    }

    public function initializeHasLockVersion(): void
    {
        // Read the version back after each update, so the model holds the
        // number the database holds.
        $this->refreshes = array_values(array_unique([...$this->refreshes, 'lock_version']));
    }

    /**
     * Save only if the stored version is still $expected.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws StaleVersionException
     */
    public function saveIfVersion(int $expected, array $options = []): bool
    {
        if ($this->exists && ! $this->isDirty()) {
            // Nothing to write, but the caller still asked a question.
            $stored = $this->newQueryWithoutScopes()->whereKey($this->getKey())->value('lock_version');

            if ((int) $stored !== $expected) {
                throw new StaleVersionException($this, $expected);
            }

            return true;
        }

        $this->expectedLockVersion = $expected;

        try {
            return $this->save($options);
        } finally {
            $this->expectedLockVersion = null;
        }
    }

    /**
     * Mirrors Model::performUpdate(), adding the version increment and, when a
     * version was expected, the condition and the check that it held.
     *
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query)
    {
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $dirty = $this->getDirtyForUpdate();

        if (count($dirty) > 0) {
            // The caller never sets the version directly.
            $dirty['lock_version'] = DB::raw('`lock_version` + 1');

            $this->setKeysForSaveQuery($query);

            if ($this->expectedLockVersion !== null) {
                $query->where($this->qualifyColumn('lock_version'), $this->expectedLockVersion);
            }

            $affected = $query->update($dirty);

            if ($affected === 0 && $this->expectedLockVersion !== null) {
                throw new StaleVersionException($this, $this->expectedLockVersion);
            }

            $this->refreshSavedAttributes();

            $this->syncChanges();

            $this->fireModelEvent('updated', false);
        }

        return true;
    }
}
