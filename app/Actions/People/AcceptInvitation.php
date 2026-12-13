<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Models\Invitation;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Turns an invitation into an account (plan section 9, "Accounts"), from the
 * "Choose your password" page (App\Http\Controllers\Auth\InvitationController).
 *
 * Under the people lock, with the invitation's row locked, so two acceptances
 * of one link (or one link and a "Cancel") happen one after the other and
 * the second finds it used:
 *
 * - it must still be acceptable (Invitations::canBeAccepted): pending,
 *   unexpired, its address free, and its inviter, read afresh, still enabled
 *   and still allowed to invite with its role;
 * - the account gets the invitation's name, address and role, never anything
 *   from the request but the password; its email is verified, since the
 *   link reached that address;
 * - the invitation is marked accepted and its hash removed: single use.
 *
 * The account has no second factor. The controller signs her in, and the
 * studio holds her on the set-up screen until she has one.
 */
final class AcceptInvitation
{
    /**
     * @throws InvitationCannotBeUsed
     */
    public function __invoke(string $tokenHash, string $password): User
    {
        return PeopleLock::run(function () use ($tokenHash, $password): User {
            $invitation = Invitation::query()->where('token_hash', $tokenHash)->lockForUpdate()->first();
            $inviter = $invitation?->invited_by === null ? null : User::query()->find($invitation->invited_by);
            $inviter = $inviter === null ? null : PeopleLock::fresh($inviter);

            if ($invitation === null || $inviter === null || ! Invitations::canBeAccepted($invitation, $inviter)) {
                throw new InvitationCannotBeUsed;
            }

            $user = new User;

            try {
                $user->forceFill([
                    'name' => $invitation->name,
                    'email' => $invitation->email,
                    'password' => $password,
                    'email_verified_at' => now(),
                ])->save();
            } catch (UniqueConstraintViolationException) {
                // Someone confirmed a change of their own address to this
                // one in the same instant (EmailChange does not take the
                // people lock). The address is taken: the invitation cannot
                // be used, as if the address had been taken a moment sooner.
                throw new InvitationCannotBeUsed;
            }
            $user->syncRoles([$invitation->role->value]);

            $invitation->forceFill([
                'accepted_at' => now(),
                'user_id' => $user->getKey(),
                'token_hash' => null,
            ])->save();

            ActivityRecorder::record(
                ActivityAction::InvitationAccepted,
                $user,
                sprintf('%s (%s) as %s, invited by %s', $user->name, $user->email, $invitation->role->label(), $inviter->name),
                $user,
            );

            return $user;
        });
    }
}
