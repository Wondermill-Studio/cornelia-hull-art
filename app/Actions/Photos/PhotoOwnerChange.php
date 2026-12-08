<?php

namespace App\Actions\Photos;

use App\Models\Contracts\HasPhotographs;
use App\Models\Exceptions\StaleVersionException;
use App\Models\Photograph;
use App\Support\ReadCommittedTransaction;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * How a change to a piece's (or page's) photographs is made on its own,
 * outside a whole save: under the same row lock and `lock_version` as the
 * save contract (App\Saving\RecordSaver, D-082), because the arrangement of
 * its photographs is part of the piece's intended state. The change runs
 * only if the version is still the one the editor knows; it then raises
 * the version, so an editor still holding the old arrangement is told the
 * piece changed rather than overwriting it.
 *
 * Inside the artwork editor's own save (work package 7), the actions'
 * apply() methods are called directly instead, under the save's lock. That
 * is the only way the studio changes a photograph: no route calls the
 * actions on their own, so a piece or page on the site changes only at its
 * Save (D-129, D-133). This class serves the actions' own tests.
 */
final class PhotoOwnerChange
{
    /**
     * @template TResult
     *
     * @param  Closure(Model&HasPhotographs): TResult  $change
     * @return array{0: TResult, 1: Model&HasPhotographs} The result and the owner as it now stands.
     *
     * @throws StaleVersionException
     */
    public static function run(Model&HasPhotographs $owner, int $lockVersion, Closure $change): array
    {
        return ReadCommittedTransaction::run(function () use ($owner, $lockVersion, $change): array {
            /** @var Model&HasPhotographs $locked */
            $locked = $owner->newQuery()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $locked->getAttribute('lock_version') !== $lockVersion) {
                throw new StaleVersionException($locked, $lockVersion);
            }

            $result = $change($locked);

            // A direct update: the version and time only, no model events.
            $locked->newQuery()->whereKey($locked->getKey())->update([
                'lock_version' => DB::raw('`lock_version` + 1'),
                'updated_at' => now(),
            ]);
            $locked->setAttribute('lock_version', $lockVersion + 1);
            $locked->syncOriginalAttribute('lock_version');

            return [$result, $locked];
        });
    }

    /**
     * Numbers the photographs that are not removed 0, 1, 2… in their
     * current order, so positions stay tidy after a change.
     */
    public static function renumber(Model&HasPhotographs $owner): void
    {
        $column = $owner->photoOwnerKind() === 'artwork' ? 'artwork_id' : 'page_id';
        $ids = Photograph::query()->where($column, $owner->getKey())->inOrder()->pluck('id');

        foreach ($ids as $position => $id) {
            Photograph::query()->whereKey($id)->where('position', '!=', $position)->update(['position' => $position]);
        }
    }
}
