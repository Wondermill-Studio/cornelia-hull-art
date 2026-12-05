<?php

namespace App\Policies;

use App\Enums\StudioPermission;
use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may do what to a person: the ownership protection of decision D-063
 * (plan section 9). The People permission lets someone into People at all;
 * everything touching an owner or ownership is decided here, from the
 * actor's role and the target's role, never by a permission.
 *
 * The domain actions in App\Actions\People call these abilities inside a
 * transaction that holds the people lock, with freshly read models, so two
 * simultaneous requests cannot both pass the last-owner check.
 */
class UserPolicy
{
    /**
     * Give someone a role. Only an owner grants or removes the owner role;
     * nobody raises anyone (themselves included) above their own level; the
     * last enabled owner cannot be demoted, even by themselves.
     */
    public function changeRole(User $actor, User $target, UserRole $role): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        $current = $target->studioRole();

        if ($current === UserRole::Owner && ! $actor->isOwner()) {
            return Response::deny('Only an owner can change an owner.');
        }

        if ($role === UserRole::Owner && ! $actor->isOwner()) {
            return Response::deny('Only an owner can make someone an owner.');
        }

        if ($role->rank() > $this->rankOf($actor)) {
            return Response::deny('You cannot give anyone a role above your own.');
        }

        if ($current === UserRole::Owner && $role !== UserRole::Owner && $this->isLastEnabledOwner($target)) {
            return Response::deny('The last owner cannot be demoted.');
        }

        return Response::allow();
    }

    /**
     * Disable someone. Nobody disables themselves; only an owner disables an
     * owner; the last enabled owner cannot be disabled.
     */
    public function disable(User $actor, User $target): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($actor->is($target)) {
            return Response::deny('You cannot disable yourself.');
        }

        if ($target->isOwner() && ! $actor->isOwner()) {
            return Response::deny('Only an owner can change an owner.');
        }

        if ($target->isOwner() && $this->isLastEnabledOwner($target)) {
            return Response::deny('The last owner cannot be disabled.');
        }

        return Response::allow();
    }

    /**
     * Re-enable a disabled person. Only an owner re-enables an owner.
     */
    public function enable(User $actor, User $target): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($target->isOwner() && ! $actor->isOwner()) {
            return Response::deny('Only an owner can change an owner.');
        }

        return Response::allow();
    }

    /**
     * Act on this person on the People screen at all. Nobody acts on
     * themselves there: their own account is changed under My account, and
     * their own role or disabled state not at all from People (another
     * person with the right does it). Checked before every People action,
     * together with the action's own ability below.
     */
    public function managePerson(User $actor, User $target): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($actor->is($target)) {
            return Response::deny('This is you. You can change your own account under My account.');
        }

        return Response::allow();
    }

    /**
     * Invite someone with this role. Only an owner invites an owner, and
     * nobody invites above their own level. Checked when the invitation is
     * sent (App\Actions\People\InvitePerson) or sent again, and again when it
     * is accepted, against whoever sent it last as they are then
     * (App\Actions\People\AcceptInvitation).
     */
    public function invite(User $actor, UserRole $role): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($role === UserRole::Owner && ! $actor->isOwner()) {
            return Response::deny('Only an owner can invite an owner.');
        }

        if ($role->rank() > $this->rankOf($actor)) {
            return Response::deny('You cannot invite anyone above your own role.');
        }

        return Response::allow();
    }

    /**
     * Send an invitation again, with a new link: the same as inviting with
     * its role, so an administrator cannot send again an owner's invitation
     * to be an owner. Whoever sends it again becomes its inviter.
     */
    public function resendInvitation(User $actor, Invitation $invitation): Response
    {
        $invite = $this->invite($actor, $invitation->role);

        if ($invite->denied() && $invitation->role === UserRole::Owner) {
            return Response::deny('Only an owner can change an invitation to be an owner.');
        }

        return $invite;
    }

    /**
     * Cancel an invitation. An invitation to be an owner touches ownership:
     * only an owner cancels it.
     */
    public function cancelInvitation(User $actor, Invitation $invitation): Response
    {
        if (! $this->managesPeople($actor)) {
            return Response::deny('You cannot manage people.');
        }

        if ($invitation->role === UserRole::Owner && ! $actor->isOwner()) {
            return Response::deny('Only an owner can change an invitation to be an owner.');
        }

        return Response::allow();
    }

    /**
     * Reset someone else's two-factor sign-in. Owner only (plan section 9,
     * "Accounts"); a person manages their own under My account.
     */
    public function resetTwoFactor(User $actor, User $target): Response
    {
        if (! $this->managesPeople($actor) || ! $actor->isOwner()) {
            return Response::deny('Only an owner can reset two-factor sign-in.');
        }

        if ($actor->is($target)) {
            return Response::deny('Manage your own two-factor sign-in under My account.');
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
        $reset = $this->resetTwoFactor($actor, $target);

        if ($reset->denied()) {
            return $actor->is($target) ? $reset : Response::deny('Only an owner can send a set-up link.');
        }

        if ($target->isDisabled()) {
            return Response::deny('Turn this account back on first.');
        }

        if ($target->hasSecondFactor()) {
            return Response::deny('Two-factor sign-in is already set up. To start again, reset it.');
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

    private function managesPeople(User $actor): bool
    {
        return $actor->holds(StudioPermission::ManagePeople);
    }

    private function rankOf(User $actor): int
    {
        return $actor->studioRole()?->rank() ?? 0;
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
