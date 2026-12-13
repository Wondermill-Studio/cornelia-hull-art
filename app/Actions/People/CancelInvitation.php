<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Models\Invitation;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Cancels a pending invitation: its link stops working at once (the hash is
 * removed) and it leaves the list. Checked by UserPolicy::cancelInvitation
 * under the people lock; logged. Nothing is deleted: the row stays until it
 * is pruned with the other old invitations.
 *
 * An invitation accepted meanwhile is refused in words (she has joined;
 * her account is turned off from the list of people). One already
 * cancelled is answered as done: it is.
 */
final class CancelInvitation
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException if the invitation was accepted meanwhile
     */
    public function __invoke(User $actor, Invitation $invitation): Invitation
    {
        return PeopleLock::run(function () use ($actor, $invitation): Invitation {
            $actor = PeopleLock::fresh($actor);
            $invitation = Invitation::query()->whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('cancelInvitation', [User::class, $invitation]);

            // Accepted meanwhile (the page was loaded before): nothing was
            // cancelled, and she now has an account. Said in words, so the
            // page does not report a cancellation that did not happen.
            if ($invitation->accepted_at !== null) {
                throw ValidationException::withMessages([
                    'invitation' => [Invitations::alreadyJoined($invitation)],
                ]);
            }

            // Cancelled already (in another tab, by someone else): what was
            // asked for is true, so it is answered as done.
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
