<?php

namespace App\Actions\Photos;

use App\Enums\ActivityAction;
use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use App\Support\ActivityRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * Brings a removed photograph back to its piece, at the end of its
 * photographs, in the state it had (live, or staged). If it had been
 * replaced, it is no longer marked so; the replacement stays.
 */
final class RestorePhoto
{
    /**
     * @return Model&HasPhotographs
     */
    public function __invoke(Model&HasPhotographs $owner, int $lockVersion, Photograph $photo): Model
    {
        return PhotoOwnerChange::run($owner, $lockVersion, fn (Model&HasPhotographs $locked) => $this->apply($locked, $photo))[1];
    }

    public function apply(Model&HasPhotographs $owner, Photograph $photo): void
    {
        $fresh = Photograph::withTrashed()->of($owner)->whereKey($photo->id)->lockForUpdate()->firstOrFail();

        if (! $fresh->trashed()) {
            throw new PhotoActionRefused('not_removed');
        }

        $column = $owner->photoOwnerKind() === 'artwork' ? 'artwork_id' : 'page_id';
        $last = Photograph::query()->where($column, $owner->getKey())->max('position');

        $fresh->restore();
        $fresh->forceFill([
            'position' => $last === null ? 0 : ((int) $last) + 1,
            'replaced_by_id' => null,
        ])->save();

        ActivityRecorder::record(ActivityAction::PhotoRestored, $owner, $owner->photoOwnerLabel().($fresh->label ? " ({$fresh->label})" : ''));
        PhotoPublisher::syncAfterCommit($fresh);
    }
}
