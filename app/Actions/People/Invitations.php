<?php

namespace App\Actions\People;

use App\Models\Invitation;
use App\Models\User;
use App\Security\LinkToken;
use App\Support\PersonName;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * What the invitation actions share: how an address is compared, whether it
 * is taken, and whether an invitation can still be accepted.
 */
final class Invitations
{
    /** Addresses are kept as sign-in compares them: trimmed, lower case. */
    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    public static function normalizeName(string $name): string
    {
        return PersonName::normalize($name);
    }

    /**
     * The answer when an invitation is acted on after it was accepted.
     */
    public static function alreadyJoined(Invitation $invitation): string
    {
        return __(':name has already joined the studio, so there is no invitation any more. To stop them signing in, turn their account off in the list of people.', [
            'name' => $invitation->name,
        ]);
    }

    public static function addressHasAccount(string $email): bool
    {
        return User::query()->where('email', $email)->exists();
    }

    /**
     * A new token for the invitation: stores its hash and returns the link.
     * Any earlier link of this invitation stops working, as its hash is gone.
     */
    public static function newLink(Invitation $invitation): string
    {
        $token = LinkToken::generate();

        $invitation->forceFill(['token_hash' => LinkToken::hash($token)]);

        return route('invitation.open', ['token' => $token]);
    }

    /**
     * The invitation whose link this is, if it can still be accepted: see
     * canBeAccepted(). Read without a lock, to show the page; accepting
     * checks again under the people lock.
     */
    public static function acceptable(?string $hash): ?Invitation
    {
        if ($hash === null) {
            return null;
        }

        $invitation = Invitation::query()->live()->where('token_hash', $hash)->first();

        return $invitation !== null && self::canBeAccepted($invitation) ? $invitation : null;
    }

    /**
     * Whether the invitation can be accepted now: pending, unexpired, its
     * address not taken by an account meanwhile, and whoever sent it still
     * enabled and still allowed to invite someone with its role (plan
     * section 9: checked again when it is accepted). If the inviter has been
     * disabled or demoted since, or is not an owner and the invitation is to
     * be an administrator or an owner (UserPolicy::invite), it is dead.
     */
    public static function canBeAccepted(Invitation $invitation, ?User $inviter = null): bool
    {
        if (! $invitation->isPending() || $invitation->token_hash === null || $invitation->isExpired()) {
            return false;
        }

        if (self::addressHasAccount($invitation->email)) {
            return false;
        }

        $inviter ??= $invitation->invited_by === null
            ? null
            : User::query()->with('roles')->find($invitation->invited_by);

        return $inviter !== null
            && ! $inviter->isDisabled()
            && Gate::forUser($inviter)->allows('invite', [User::class, $invitation->role]);
    }
}
