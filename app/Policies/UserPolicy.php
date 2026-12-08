<?php

namespace App\Policies;

use App\Enums\StudioPermission;
use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may do what to a person: the ownership protection of decision D-063
 * (plan section 9) and the owner's decision that administrator account
 * management is owner-only. The People permission lets someone into People
 * at all; what they may do there is decided here, from the actor's role and
 * the target's role, never by a permission:
 *
 * - an owner manages anyone, except that the last enabled owner can never
 *   be demoted or disabled;
 * - anyone else with the People permission (an administrator) manages
 *   editors only: invites them, sends again or cancels their invitations,
 *   disables and re-enables them. Never an administrator or an owner, never
 *   an invitation to be one, never a role (the only role she could give an
 *   editor is editor), never a two-factor reset or a set-up link.
 *
 * The domain actions in App\Actions\People call these abilities inside a
 * transaction that holds the people lock, with freshly read models, so two
 * simultaneous requests cannot both pass the last-owner check.
 */
class UserPolicy
{
    /**
     * Give someone a role. Only an owner changes anyone's role: an
     * administrator manages editors only, and could make one nothing but an
     * editor. The last enabled owner cannot be demoted, even by themselves.
     */
    public function changeRole(User $actor, User $target, UserRole $role): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if (! $actor->isOwner()) {
            return $this->ownerOnlyTarget($actor, $target)
                ?? Response::deny('Only an owner can change someone’s role.');
        }

        if ($target->isOwner() && $role !== UserRole::Owner && $this->isLastEnabledOwner($target)) {
            return Response::deny('The last owner must stay an owner.');
        }

        return Response::allow();
    }

    /**
     * Disable someone. Nobody disables themselves; only an owner disables an
     * owner or an administrator; the last enabled owner cannot be disabled.
     */
    public function disable(User $actor, User $target): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($actor->is($target)) {
            return Response::deny('You cannot turn off your own account.');
        }

        if ($refusal = $this->ownerOnlyTarget($actor, $target)) {
            return $refusal;
        }

        if ($target->isOwner() && $this->isLastEnabledOwner($target)) {
            return Response::deny('The last owner cannot be turned off.');
        }

        return Response::allow();
    }

    /**
     * Re-enable a disabled person. Only an owner re-enables an owner or an
     * administrator.
     */
    public function enable(User $actor, User $target): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        return $this->ownerOnlyTarget($actor, $target) ?? Response::allow();
    }

    /**
     * Act on this person on the People screen at all. Nobody acts on
     * themselves there: their own account is changed under My account, and
     * their own role or disabled state not at all from People (another
     * person with the right does it). Only an owner acts on an owner or an
     * administrator. Checked before every People action, together with the
     * action's own ability above or below, which checks the same again.
     */
    public function managePerson(User $actor, User $target): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($actor->is($target)) {
            return Response::deny('This is you. You can change your own account under My account.');
        }

        return $this->ownerOnlyTarget($actor, $target) ?? Response::allow();
    }

    /**
     * Invite someone with this role. Only an owner invites an owner or an
     * administrator; an administrator invites editors only. Checked when the
     * invitation is sent (App\Actions\People\InvitePerson) or sent again,
     * and again when it is accepted, against whoever sent it last as they
     * are then (App\Actions\People\AcceptInvitation): an invitation to be
     * an administrator sent by someone who is now only an administrator
     * cannot be accepted.
     */
    public function invite(User $actor, UserRole $role): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($role !== UserRole::Editor && ! $actor->isOwner()) {
            return Response::deny(sprintf('Only an owner can invite an %s.', strtolower($role->label())));
        }

        return Response::allow();
    }

    /**
     * Send an invitation again, with a new link. Only an owner touches an
     * invitation to be an owner or an administrator. Whoever sends it again
     * becomes its inviter.
     */
    public function resendInvitation(User $actor, Invitation $invitation): Response
    {
        return $this->manageInvitation($actor, $invitation);
    }

    /**
     * Cancel an invitation (or close an expired one when inviting the same
     * address again). Only an owner touches an invitation to be an owner or
     * an administrator.
     */
    public function cancelInvitation(User $actor, Invitation $invitation): Response
    {
        return $this->manageInvitation($actor, $invitation);
    }

    /**
     * Reset someone else's two-factor sign-in. Owner only (plan section 9,
     * "Accounts"); a person manages their own under My account.
     */
    public function resetTwoFactor(User $actor, User $target): Response
    {
        if ($refusal = $this->ownerActsOnSomeoneElse($actor, $target)) {
            return $refusal;
        }

        // A reset emails a set-up link, which would work if the account were
        // turned back on within its 72 hours.
        if ($target->isDisabled()) {
            return Response::deny('Turn this account back on first.');
        }

        return Response::allow();
    }

    /**
     * Email someone a new set-up link (App\Security\SetUpLinks), for a person
     * who has no second factor and whose link has expired or been lost. Like
     * the reset it follows, owner only: the link lets whoever also knows the
     * password choose the person's second factor.
     */
    public function sendSetUpLink(User $actor, User $target): Response
    {
        if ($refusal = $this->ownerActsOnSomeoneElse($actor, $target)) {
            return $actor->is($target) ? $refusal : Response::deny('Only an owner can send a set-up link.');
        }

        if ($target->isDisabled()) {
            return Response::deny('Turn this account back on first.');
        }

        if ($target->hasSecondFactor()) {
            return Response::deny('Their second step is already set up. To start again, reset it.');
        }

        return Response::allow();
    }

    /**
     * Change a person's name, email, password, two-factor or passkeys. Only
     * the person themselves: no one changes another person's credentials
     * (the owner-only two-factor reset above is the one exception).
     */
    public function updateAccount(User $actor, User $target): Response
    {
        return $actor->is($target) && ! $actor->isDisabled()
            ? Response::allow()
            : Response::deny('Only the account holder can change their own account.');
    }

    /**
     * Why this is not an owner acting on someone else, or null if it is: the
     * owner-only abilities over another person's sign-in.
     */
    private function ownerActsOnSomeoneElse(User $actor, User $target): ?Response
    {
        if (! $this->managesPeople($actor) || ! $actor->isOwner()) {
            return Response::deny('Only an owner can reset someone’s second step.');
        }

        if ($actor->is($target)) {
            return Response::deny('Change your own second step under My account.');
        }

        return null;
    }

    private function managesPeople(User $actor): bool
    {
        return $actor->holds(StudioPermission::ManagePeople);
    }

    /**
     * Why someone who is not an owner may not act on this person, or null
     * if they may: anyone but an owner manages editors only. Someone with no
     * role at all is left to an owner too, so nothing is allowed by default.
     */
    private function ownerOnlyTarget(User $actor, User $target): ?Response
    {
        if ($actor->isOwner()) {
            return null;
        }

        return match ($target->studioRole()) {
            UserRole::Editor => null,
            UserRole::Owner => Response::deny('Only an owner can change an owner.'),
            UserRole::Administrator => Response::deny('Only an owner can change an administrator.'),
            null => Response::deny('Only an owner can change someone who has no role.'),
        };
    }

    private function manageInvitation(User $actor, Invitation $invitation): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($invitation->role !== UserRole::Editor && ! $actor->isOwner()) {
            return Response::deny(sprintf('Only an owner can change an invitation to be an %s.', strtolower($invitation->role->label())));
        }

        return Response::allow();
    }

    /**
     * Whether no other enabled owner would remain without this person.
     * A locking read, so inside the people transaction it sees the latest
     * committed state rather than an older snapshot.
     */
    private function isLastEnabledOwner(User $target): bool
    {
        return User::query()
            ->enabledOwners()
            ->whereKeyNot($target->getKey())
            ->lockForUpdate()
            ->doesntExist();
    }
}
