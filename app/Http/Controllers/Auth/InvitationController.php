<?php

namespace App\Http\Controllers\Auth;

use App\Actions\People\AcceptInvitation;
use App\Actions\People\InvitationCannotBeUsed;
use App\Actions\People\Invitations;
use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Notifications\LinkExpiry;
use App\Security\LinkToken;
use App\Security\OpenedLink;
use App\Security\PendingSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The invitation link and the "Choose your password" page (plan section 9,
 * "Accounts"). Outside the studio: whoever opens it has no account yet.
 *
 * 1. open(): the emailed address, /invitation/{token}. It looks nothing up.
 *    It gives the session a new id, then keeps only the token's hash in it
 *    (never the token), for an hour (OpenedLink), and at once redirects to
 *    /invitation, so the token leaves the
 *    address bar and history and is never sent on as a referrer. Every
 *    token, good or bad, gets this same answer.
 * 2. show(): /invitation. If the hash names an invitation that can be
 *    accepted (Invitations::canBeAccepted), the page shows the name and
 *    address it was sent to, not editable, and asks for a password. Anything
 *    else (no link opened, a malformed, unknown, expired, used, cancelled or
 *    resent link, an inviter who has lost the right, an address taken since)
 *    gets one and the same "This link cannot be used" page.
 * 3. accept(): the password, with the same rules as everywhere
 *    (PasswordValidationRules). Only the password is read from the request:
 *    name, address and role come from the invitation (AcceptInvitation).
 *    Then she is signed in as her own first sign-in would: a new session id
 *    (no fixation), no "remember me", no sign-in left waiting, the password
 *    just typed counting as fresh authentication. She lands on the
 *    two-factor set-up screen, which the studio holds her on until done.
 *
 * Signed in already, as anyone: neither page shows the invitation, and
 * nothing is accepted. She is asked to sign out first.
 *
 * All three are rate-limited per network address (FortifyServiceProvider,
 * "emailed-links" and "accept-invitation").
 */
class InvitationController extends Controller
{
    use PasswordValidationRules;

    private const SESSION_KEY = 'invitation_link';

    public function open(Request $request, string $token): RedirectResponse
    {
        if ($request->user() === null) {
            // A new session id first (OpenedLink): a session planted in this
            // browser beforehand gains nothing. Done for every token, good
            // or bad, so the answer does not differ.
            OpenedLink::remember($request, self::SESSION_KEY, (string) LinkToken::hashIfWellFormed($token));
        }

        return self::private(to_route('invitation.show', status: 303));
    }

    public function show(Request $request): Response
    {
        if ($request->user() !== null) {
            return LinkPages::signedIn($request);
        }

        $invitation = Invitations::acceptable($this->hash($request));

        if ($invitation === null) {
            return LinkPages::unusable();
        }

        return Inertia::render('auth/accept-invitation', [
            // Not 'name': that is the site's name, shared with every page.
            'invitedName' => $invitation->name,
            'email' => $invitation->email,
            'role' => $invitation->role->label(),
            'inviter' => $invitation->inviter?->name,
            'expiresAt' => LinkExpiry::words($invitation->expires_at),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function accept(Request $request, AcceptInvitation $accept): RedirectResponse
    {
        $hash = $this->hash($request);

        if ($request->user() !== null || ! Invitations::acceptable($hash) instanceof Invitation) {
            return to_route('invitation.show');
        }

        /** @var array{password: string} $data */
        $data = $request->validate(['password' => $this->passwordRules()]);

        try {
            $user = $accept((string) $hash, $data['password']);
        } catch (InvitationCannotBeUsed) {
            return to_route('invitation.show');
        }

        OpenedLink::forget($request, self::SESSION_KEY);
        PendingSignIn::forget($request);

        Auth::guard('web')->login($user);

        $request->session()->regenerate(true);
        $request->session()->regenerateToken();
        $request->session()->passwordConfirmed();

        return to_route('studio.secure-account');
    }

    private function hash(Request $request): ?string
    {
        $hash = OpenedLink::recall($request, self::SESSION_KEY);

        return $hash === '' ? null : $hash;
    }

    /**
     * No referrer and no caching for an answer to an address that holds a
     * token.
     */
    public static function private(RedirectResponse $response): RedirectResponse
    {
        return $response->withHeaders([
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
