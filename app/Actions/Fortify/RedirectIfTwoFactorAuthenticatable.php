<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Security\TrustedDevices;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable as FortifyRedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;
use LogicException;

/**
 * The second step of password sign-in, and the only place a trusted device
 * is consulted (plan section 9, "Trusted devices"). Replaces Fortify's step of
 * the same name through Fortify::redirectUserForTwoFactorAuthenticationUsing().
 *
 * It runs after the throttle on the sign-in route and before anyone is signed
 * in. In order:
 *
 * 1. Anything an earlier, unfinished sign-in left in the session (the person
 *    waiting for a code, and their "remember me") is forgotten.
 * 2. The email and password are checked for one person, by Fortify's own
 *    validateCredentials() through the authenticateUsing callback
 *    (FortifyServiceProvider), which refuses a disabled account. A wrong
 *    password or disabled account stops here with the usual message.
 * 3. That person has an authenticator app:
 *    - and this browser's trusted-device cookie names an unexpired device of
 *      theirs: the code is skipped, and sign-in continues;
 *    - otherwise: the code is asked for (Fortify's challenge).
 * 4. No app, but a passkey: the password alone is only one factor, so it
 *    does not sign in. She is told to use her passkey.
 * 5. Neither: a new person, or one whose two-factor an owner has reset.
 *    Signed in, and then held on the set-up screen (EnsureSecondFactor)
 *    until she has one.
 */
final class RedirectIfTwoFactorAuthenticatable extends FortifyRedirectIfTwoFactorAuthenticatable
{
    public function __construct(
        StatefulGuard $guard,
        LoginRateLimiter $limiter,
        private readonly TrustedDevices $trustedDevices,
    ) {
        parent::__construct($guard, $limiter);
    }

    /**
     * @param  Request  $request
     * @param  callable  $next
     * @return mixed
     */
    public function handle($request, $next)
    {
        $request->session()->forget(['login.id', 'login.remember']);

        $user = $this->validateCredentials($request);

        if (! $user instanceof User) {
            throw new LogicException('Sign-in found no person after checking the password.');
        }

        if ($user->hasAuthenticatorApp()) {
            return $this->trustedDevices->recognise($request, $user) !== null
                ? $next($request)
                : $this->twoFactorChallengeResponse($request, $user);
        }

        if ($user->passkeys()->exists()) {
            throw ValidationException::withMessages([
                Fortify::username() => [__('This account signs in with a passkey. Choose “Sign in with a passkey” above.')],
            ]);
        }

        return $next($request);
    }
}
