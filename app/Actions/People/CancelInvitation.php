<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Models\Invitation;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Cancels a pending invitation: its link stops working at once (the hash is
 * removed) and it leaves the list. Checked by UserPolicy::cancelInvitation
 * under the people lock; logged. Nothing is deleted: the row stays until it
 * is pruned with the other old invitations.
 */
final class CancelInvitation
{
    /**
     * @throws AuthorizationException
     */
    public function __invoke(User $actor, Invitation $invitation): Invitation
    {
        return PeopleLock::run(function () use ($actor, $invitation): Invitation {
            $actor = PeopleLock::fresh($actor);
            $invitation = Invitation::query()->whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('cancelInvitation', [User::class, $invitation]);

            if (! $invitation->isPending()) {
                return $invitation;
            }

            $invitation->forceFill(['cancelled_at' => now(), 'token_hash' => null])->save();

            ActivityRecorder::record(
                ActivityAction::InvitationCancelled,
                $invitation,
                sprintf('%s (%s)', $invitation->name, $invitation->email),
                $actor,
            );

            return $invitation;
        });
    }
}
