<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Enums\UserRole;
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
 * Invites someone by name, email and role (plan section 9, "Accounts").
 * Checked by UserPolicy::invite under the people lock, so an administrator
 * invites editors only; only an owner invites an administrator or an owner.
 *
 * Refused when the address already has an account, or already has an
 * invitation whose link still works (one at a time per address; the list
 * offers "Send again" instead). An earlier invitation to the address whose
 * link has expired is closed (cancelled, and logged as such), so the list
 * shows only the new one; that needs UserPolicy::cancelInvitation for each,
 * and the invitation is refused, in words, if it is not allowed.
 *
 * No account is made until the invitation is accepted
 * (AcceptInvitation). The email carries the only copy of the link's token;
 * the database keeps its hash. Logged without the link.
 */
final class InvitePerson
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, string $name, string $email, UserRole $role): Invitation
    {
        $name = Invitations::normalizeName($name);
        $email = Invitations::normalizeEmail($email);

        [$invitation, $link, $inviter] = PeopleLock::run(function () use ($actor, $name, $email, $role): array {
            $actor = PeopleLock::fresh($actor);

            Gate::forUser($actor)->authorize('invite', [User::class, $role]);

            if (Invitations::addressHasAccount($email)) {
                throw ValidationException::withMessages([
                    'email' => [__('Someone already signs in with this email address. They are in the list below.')],
                ]);
            }

            $pending = Invitation::query()->pending()->where('email', $email)->lockForUpdate()->get();

            if ($pending->contains(fn (Invitation $earlier) => ! $earlier->isExpired())) {
                throw ValidationException::withMessages([
                    'email' => [__('This address already has an invitation waiting. You can send it again from the list below.')],
                ]);
            }

            // Expired ones are closed, so the list shows only the new one.
            // Closing is cancelling, so it needs the same right
            // (UserPolicy::cancelInvitation: an administrator cannot close
            // an invitation to be an owner or an administrator) and is
            // logged as such.
            foreach ($pending as $earlier) {
                $decision = Gate::forUser($actor)->inspect('cancelInvitation', [User::class, $earlier]);

                if ($decision->denied()) {
                    throw ValidationException::withMessages([
                        'email' => [__('This address has an earlier invitation that has expired, and you cannot replace it. :reason', ['reason' => $decision->message()])],
                    ]);
                }
            }

            foreach ($pending as $earlier) {
                $earlier->forceFill(['cancelled_at' => now(), 'token_hash' => null])->save();

                ActivityRecorder::record(
                    ActivityAction::InvitationCancelled,
                    $earlier,
                    sprintf('%s (%s), expired, replaced by a new invitation', $earlier->name, $earlier->email),
                    $actor,
                );
            }

            $invitation = new Invitation;
            $invitation->forceFill([
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'invited_by' => $actor->getKey(),
                'sent_at' => now(),
                'expires_at' => now()->addHours(Invitation::HOURS),
            ]);
            $link = Invitations::newLink($invitation);
            $invitation->save();

            ActivityRecorder::record(
                ActivityAction::PersonInvited,
                $invitation,
                sprintf('%s (%s) as %s', $name, $email, $role->label()),
                $actor,
            );

            return [$invitation, $link, $actor];
        });

        // After the transaction has committed, so no email is sent for an
        // invitation that does not exist.
        MailAllowance::sentByStudio();
        Notification::route('mail', $invitation->email)
            ->notify(new InvitationToStudio($link, $invitation->name, $inviter->name, $invitation->role, $invitation->expires_at));

        return $invitation;
    }
}
