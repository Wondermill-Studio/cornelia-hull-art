<?php

namespace App\Actions\Fortify;

use Closure;
use Illuminate\Http\Request;

/**
 * The last step of password sign-in: having just typed her password, she
 * has authenticated freshly (D-088), so the next fifteen minutes need no
 * second "confirm your password". Without it a new person would be asked for
 * the password she has just typed before she could set up two-factor.
 *
 * The two-factor challenge (TwoFactorChallengeController) and passkey
 * sign-in (PasskeyLoginController) do the same. A "remember me" cookie does
 * not: it is not a fresh authentication.
 */
final class ConfirmPasswordOnSignIn
{
    public function handle(Request $request, Closure $next): mixed
    {
        $request->session()->passwordConfirmed();

        return $next($request);
    }
}
