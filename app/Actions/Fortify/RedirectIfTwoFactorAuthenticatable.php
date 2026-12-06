<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Security\PendingSignIn;
use App\Security\SetUpLinks;
use App\Security\SignInLimits;
use App\Security\TrustedDevices;
use App\Support\WaitInWords;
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
 *    waiting for a code) is forgotten, and any "remember me" the request
 *    asks for is ignored: the studio issues no remember-me cookie.
 * 2. The account is looked up by the address (printable ASCII only), and
 *    this try takes its turn under the account's limit of twenty wrong
 *    passwords an hour (SignInLimits), before anything is checked. Unknown
 *    addresses are limited the same way. If the turn is past the limit, the
 *    account is paused and the password is not checked, unless this browser
 *    holds a trusted device of that very account that still has some of its
 *    own few tries during a pause: then that device's turn is taken too.
 *    Otherwise the answer is "paused".
 * 3. The email and password are checked for one person, by Fortify's own
 *    validateCredentials() through the authenticateUsing callback
 *    (FortifyServiceProvider), which refuses a disabled account. A wrong
 *    password or disabled account stops here with the usual message; its
 *    turns stay counted, and a trusted device whose tries are used up is no
 *    longer trusted. A right password gives its turns back.
 * 4. That person has an authenticator app:
 *    - and this browser's trusted-device cookie names an unexpired device of
 *      theirs: the code is skipped, and sign-in continues;
 *    - otherwise: the code is asked for (Fortify's challenge), and the wait
 *      is fingerprinted (PendingSignIn) so a password change or any
 *      RevokeAccess ends it.
 * 5. No app, but a passkey: the password alone is only one factor, so it
 *    does not sign in. She is told to use her passkey.
 * 6. Neither: a person who has not set up a second factor yet (after an
 *    owner's reset, or made by studio:create-owner). The password alone is
 *    enough only in a browser that has just opened a set-up link for this
 *    account (SetUpLinks::claim, which uses the link up; security review
 *    finding M-5). Then she is signed in and held on the set-up screen
 *    (EnsureSecondFactor) until she has one. Otherwise she is refused with
 *    SetUpLinks::REFUSED, which tells her what to do and says nothing a
 *    correct password does not already say. It is not counted as a wrong
 *    password: the password was right.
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
        PendingSignIn::forget($request);
        $request->merge(['remember' => false]);

        $email = $request->input(Fortify::username());
        $account = SignInLimits::isAcceptableAddress($email)
            ? User::query()->where('email', $email)->first()
            : null;

        // The turn is taken before the password is checked (step 2).
        $device = null;

        if (! SignInLimits::reservePassword($account, $email)) {
            $device = $account !== null ? $this->trustedDevices->current($request, $account) : null;

            if ($device === null || ! SignInLimits::reserveDeviceWhilePaused($device)) {
                throw ValidationException::withMessages([
                    Fortify::username() => [__('Too many wrong passwords for this account, so signing in with a password is paused. Please try again in :wait, or sign in with a passkey.', [
                        'wait' => WaitInWords::until(SignInLimits::passwordPausedUntil($account, $email)),
                    ])],
                ]);
            }
        }

        try {
            $user = $this->validateCredentials($request);
        } catch (ValidationException $exception) {
            SignInLimits::passwordFailed($account, $email, $device);

            throw $exception;
        }

        SignInLimits::passwordSucceeded($account, $email, $device);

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

        if (! SetUpLinks::claim($request, $user)) {
            throw ValidationException::withMessages([
                Fortify::username() => [__(SetUpLinks::REFUSED)],
            ]);
        }

        return $next($request);
    }

    /**
     * Fortify's challenge, with the wait fingerprinted.
     *
     * @param  Request  $request
     * @param  User  $user
     * @return mixed
     */
    protected function twoFactorChallengeResponse($request, $user)
    {
        $response = parent::twoFactorChallengeResponse($request, $user);

        PendingSignIn::start($request, $user);

        return $response;
    }
}
