<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-factor is required for every studio account (D-065). A person with
 * neither a confirmed authenticator app nor a passkey is sent to the set-up
 * screen from every studio route, and can use nothing else in the studio
 * until one is in place. Runs last in the studio group (routes/studio.php),
 * so the route-by-role test checks it is on every studio route.
 *
 * How such a session comes to exist at all (security review finding M-5):
 * accepting an invitation (App\Actions\People\AcceptInvitation), or signing
 * in with the password in a browser that has just opened a set-up link for
 * that account (App\Security\SetUpLinks, checked at sign-in by
 * App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable). The password
 * alone does not open one. Sessions that were already held here before that
 * rule stay valid until they end; nothing else is needed for them, as this
 * gate still holds them here.
 *
 * Outside the studio she can still reach what setting up needs: Fortify's
 * /user/two-factor-* and the passkey routes under /user/passkeys, the
 * fresh-authentication prompt, and sign out. None of those show or change
 * anything in the studio.
 */
class EnsureSecondFactor
{
    /** Studio routes open to a person without a second factor. */
    public const ALLOWED_ROUTES = ['studio.secure-account'];

    public const MESSAGE = 'Set up the second step of your sign-in before using the studio.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User
            || in_array($request->route()?->getName(), self::ALLOWED_ROUTES, true)
            || $user->hasSecondFactor()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, self::MESSAGE);
        }

        return redirect()->route('studio.secure-account');
    }
}
