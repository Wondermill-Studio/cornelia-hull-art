<?php

namespace App\Actions\Photos;

use App\Enums\ActivityAction;
use App\Enums\PhotoState;
use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use App\Support\ActivityRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * "Replace a photo" (plan section 6): the new photograph, already uploaded
 * to the same piece, takes the old one's place, label and alt text (where
 * the old one had them) and its state; the old one becomes a removed photo
 * linked to its replacement. No file is overwritten or deleted; the old
 * one's public copies are withdrawn and the new one's published when its
 * sizes are ready and the piece is on the site.
 *
 * On a draft (or when the old photo is itself staged) it takes effect at
 * once. On a piece or page that is on the site, the public piece changes
 * only at her Save (D-067, D-127): asking for it records the replacement
 * on the old photo (`replaced_by_id`, while it is still live) and changes
 * nothing else. The old photo stays live and public, the new one staged
 * and private, until StagedPhotos::adopt() makes the swap inside the Save;
 * StagedPhotos::discard() forgets it.
 */
final class ReplacePhoto
{
    /**
     * @return Model&HasPhotographs
     */
    public function __invoke(Model&HasPhotographs $owner, int $lockVersion, Photograph $old, Photograph $new): Model
    {
        return PhotoOwnerChange::run($owner, $lockVersion, fn (Model&HasPhotographs $locked) => $this->request($locked, $old, $new))[1];
    }

    /**
     * Under the owner's lock: at once on a draft, at Save on the site.
     */
    public function request(Model&HasPhotographs $owner, Photograph $old, Photograph $new): void
    {
        [$freshOld, $freshNew] = $this->lockPair($owner, $old, $new);

        if (! $owner->isOnSite() || $freshOld->state !== PhotoState::Live) {
            $this->swap($owner, $freshOld, $freshNew);

            return;
        }

        $freshOld->forceFill(['replaced_by_id' => $freshNew->id])->save();
    }

    /**
     * Makes the swap now, whatever the owner's standing: for the editor's
     * Save (StagedPhotos::adopt()), under its lock.
     */
    public function apply(Model&HasPhotographs $owner, Photograph $old, Photograph $new): void
    {
        [$freshOld, $freshNew] = $this->lockPair($owner, $old, $new);

        $this->swap($owner, $freshOld, $freshNew);
    }

    /**
     * @return array{0: Photograph, 1: Photograph}
     */
    private function lockPair(Model&HasPhotographs $owner, Photograph $old, Photograph $new): array
    {
        $photos = Photograph::withTrashed()->of($owner)->whereKey([$old->id, $new->id])->lockForUpdate()->get()->keyBy('id');
        $freshOld = $photos->get($old->id);
        $freshNew = $photos->get($new->id);

        if ($freshOld === null || $freshNew === null || $freshOld->id === $freshNew->id || $freshNew->trashed()) {
            throw new PhotoActionRefused('replacement');
        }

        if ($freshOld->trashed()) {
            throw new PhotoActionRefused('replaced_removed');
        }

        return [$freshOld, $freshNew];
    }

    private function swap(Model&HasPhotographs $owner, Photograph $freshOld, Photograph $freshNew): void
    {
        $freshNew->forceFill([
            'position' => $freshOld->position,
            'label' => filled($freshOld->label) ? $freshOld->label : $freshNew->label,
            'caption' => filled($freshOld->caption) ? $freshOld->caption : $freshNew->caption,
            'alt_text' => filled($freshOld->alt_text) ? $freshOld->alt_text : $freshNew->alt_text,
            'state' => $freshOld->state,
        ])->save();

        $freshOld->forceFill(['replaced_by_id' => $freshNew->id])->save();
        $freshOld->delete();
        PhotoOwnerChange::renumber($owner);

        ActivityRecorder::record(ActivityAction::PhotoReplaced, $owner, $owner->photoOwnerLabel().($freshOld->label ? " ({$freshOld->label})" : ''));
        PhotoPublisher::syncAfterCommit($freshOld);
        PhotoPublisher::syncAfterCommit($freshNew);
    }
}
