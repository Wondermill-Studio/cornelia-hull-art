<?php

namespace App\Security;

use App\Models\SetUpLink;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who may sign in with a password alone to an account that has no second
 * factor yet (security review finding M-5; D-065).
 *
 * Such an account (new, or after an owner's reset) has only its password
 * standing between anyone who knows it and the set-up screen, where whoever
 * gets there first could enrol a factor of their own. So the password alone
 * is not enough: it signs in only in a browser that has just opened a valid
 * set-up link for that very account, emailed to the person.
 *
 * 1. issue(): a new link replaces any earlier one (one per person). Called by
 *    App\Actions\Account\ResetTwoFactor (the owner's reset),
 *    App\Actions\People\SendSetUpLink ("Send a new set-up link" in People)
 *    and the console commands studio:create-owner and studio:set-up-link.
 *    The database keeps only the token's hash (LinkToken); 72 hours.
 * 2. open(): the link's address (App\Http\Controllers\Auth\SetUpLinkController).
 *    If it names a live link of an enabled account, this browser's session
 *    remembers the link's hash and when it was opened. Opening changes
 *    nothing in the database, so a mail scanner that follows the link uses
 *    nothing up. The session gets a new id before it is remembered
 *    (OpenedLink), so a session planted in the browser gains nothing.
 * 3. claim(): password sign-in of an account with no second factor
 *    (App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable), after the
 *    password has been checked. It succeeds only if this session opened, in
 *    the last hour, a link that is still live and belongs to the account
 *    signing in. The link is deleted as it is claimed; the deletion is the
 *    claim, so of two sign-ins at once only one succeeds. Single use.
 *
 * Anything else (no link opened here, another account's link, an expired,
 * replaced or used link, a link opened more than an hour ago) is refused with
 * one message, REFUSED, which says only what a correct password already
 * reveals: that this account has not finished setting up.
 *
 * Accepting an invitation signs the new person in directly
 * (App\Actions\People\AcceptInvitation), as this would: the invitation link
 * proved the same thing.
 */
final class SetUpLinks
{
    /** How long a link works. */
    public const HOURS = 72;

    /** How long after opening the link this browser may sign in with it. */
    public const SESSION_MINUTES = OpenedLink::MINUTES;

    public const REFUSED = 'This account has not finished setting up how it signs in. Open the set-up link we emailed you, then sign in here. If the link no longer works, ask the person who looks after the site to send you a new one.';

    private const SESSION_KEY = 'set_up_link';

    /**
     * A new link for the person, replacing any earlier one. Returns its
     * address, which holds the token: email it or show it to the person
     * only, never log it.
     */
    public static function issue(User $user): string
    {
        $token = LinkToken::generate();

        SetUpLink::query()->where('user_id', $user->getKey())->delete();
        SetUpLink::query()->create([
            'user_id' => $user->getKey(),
            'token_hash' => LinkToken::hash($token),
            'expires_at' => now()->addHours(self::HOURS),
        ]);

        return route('set-up.open', ['token' => $token]);
    }

    /**
     * The link was opened in this browser. True if it is live, and then this
     * session may sign in to its account once.
     */
    public static function open(Request $request, mixed $token): bool
    {
        $hash = LinkToken::hashIfWellFormed($token);

        $live = $hash !== null && SetUpLink::query()
            ->where('token_hash', $hash)
            ->where('expires_at', '>', now())
            ->whereHas('user', fn ($user) => $user->whereNull('disabled_at'))
            ->exists();

        if ($live) {
            // A new session id first (OpenedLink): a session planted in
            // this browser beforehand gains nothing.
            OpenedLink::remember($request, self::SESSION_KEY, (string) $hash);
        }

        return $live;
    }

    /**
     * At password sign-in, the password already checked: whether this
     * browser may go on, for an account with no second factor. Uses the
     * link up if so.
     */
    public static function claim(Request $request, User $user): bool
    {
        $hash = OpenedLink::recall($request, self::SESSION_KEY);

        if ($hash === null) {
            return false;
        }

        $claimed = SetUpLink::query()
            ->where('user_id', $user->getKey())
            ->where('token_hash', $hash)
            ->where('expires_at', '>', now())
            ->delete();

        if ($claimed !== 1) {
            return false;
        }

        OpenedLink::forget($request, self::SESSION_KEY);

        return true;
    }

    /**
     * Whether the person has a link that has not expired: for the People
     * screen.
     */
    public static function pendingFor(User $user): ?SetUpLink
    {
        return SetUpLink::query()->where('user_id', $user->getKey())->where('expires_at', '>', now())->first();
    }
}
