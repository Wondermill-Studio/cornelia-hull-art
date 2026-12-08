<?php

namespace App\Actions\Photos;

use App\Enums\ActivityAction;
use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use App\Support\ActivityRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * "Remove" a photograph from a piece (plan section 6): a soft delete. The
 * source and the sizes stay; the public copies are withdrawn. It is listed
 * under "Removed photos" with Restore (RestorePhoto).
 */
final class RemovePhoto
{
    /**
     * @return Model&HasPhotographs The owner as it now stands.
     */
    public function __invoke(Model&HasPhotographs $owner, int $lockVersion, Photograph $photo): Model
    {
        return PhotoOwnerChange::run($owner, $lockVersion, fn (Model&HasPhotographs $locked) => $this->apply($locked, $photo))[1];
    }

    /**
     * Under the owner's lock, with the version already checked.
     */
    public function apply(Model&HasPhotographs $owner, Photograph $photo): void
    {
        $fresh = Photograph::withTrashed()->of($owner)->whereKey($photo->id)->lockForUpdate()->firstOrFail();

        if ($fresh->trashed()) {
            throw new PhotoActionRefused('already_removed');
        }

        $fresh->delete();
        PhotoOwnerChange::renumber($owner);
        ActivityRecorder::record(ActivityAction::PhotoRemoved, $owner, $this->summary($owner, $fresh));
        PhotoPublisher::syncAfterCommit($fresh);
    }

    private function summary(Model&HasPhotographs $owner, Photograph $photo): string
    {
        return $owner->photoOwnerLabel().($photo->label !== null && $photo->label !== '' ? " ({$photo->label})" : '');
    }
}
