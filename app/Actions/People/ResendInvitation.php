<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationToStudio;
use App\Security\MailAllowance;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Sends a pending invitation again, expired or not, with a new link that
 * works for another 72 hours. The old link stops working at once: its hash
 * is replaced. Checked by UserPolicy::resendInvitation (the same as inviting
 * with its role) under the people lock; whoever sends it again becomes its
 * inviter, and is the one checked when it is accepted. Logged.
 */
final class ResendInvitation
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, Invitation $invitation): Invitation
    {
        [$invitation, $link, $inviter] = PeopleLock::run(function () use ($actor, $invitation): array {
            $actor = PeopleLock::fresh($actor);
            $invitation = Invitation::query()->whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('resendInvitation', [User::class, $invitation]);

            if ($invitation->accepted_at !== null) {
                throw ValidationException::withMessages([
                    'invitation' => [Invitations::alreadyJoined($invitation)],
                ]);
            }

            if (! $invitation->isPending()) {
                throw ValidationException::withMessages([
                    'invitation' => [__('This invitation was cancelled, so it was not sent again.')],
                ]);
            }

            if (Invitations::addressHasAccount($invitation->email)) {
                throw ValidationException::withMessages([
                    'invitation' => [__('Someone now signs in with this email address, so the invitation was not sent again.')],
                ]);
            }

            $invitation->forceFill([
                'invited_by' => $actor->getKey(),
                'sent_at' => now(),
                'expires_at' => now()->addHours(Invitation::HOURS),
            ]);
            $link = Invitations::newLink($invitation);
            $invitation->save();

            ActivityRecorder::record(
                ActivityAction::InvitationResent,
                $invitation,
                sprintf('%s (%s) as %s', $invitation->name, $invitation->email, $invitation->role->label()),
                $actor,
            );

            return [$invitation, $link, $actor];
        });

        MailAllowance::sentByStudio();
        Notification::route('mail', $invitation->email)
            ->notify(new InvitationToStudio($link, $invitation->name, $inviter->name, $invitation->role, $invitation->expires_at));

        return $invitation;
    }
}
