<?php

namespace App\Http\Controllers\Auth;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Security\PendingSignIn;
use App\Security\SignInLimits;
use App\Security\TrustedDevices;
use App\Support\ActivityRecorder;
use App\Support\WaitInWords;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Fortify's two-factor challenge (POST /two-factor-challenge), with these
 * additions. Bound in place of Fortify's controller (FortifyServiceProvider),
 * so its route, its "guest" middleware and its rate limit (five a minute) are
 * Fortify's.
 *
 * - A person disabled, or whose authenticator app was turned off or reset,
 *   since they typed their password is sent back to sign in, told nothing.
 *   So is a wait older than ten minutes, or one whose password has changed
 *   or whose access was revoked since (PendingSignIn).
 * - Twenty wrong codes (app or recovery) a day per account pause signing in
 *   with a code (SignInLimits); each try takes its turn before the code is
 *   checked, each refused code counts, and a right one gives its turn back.
 * - No "remember me", whatever the request says.
 * - After a correct code from the authenticator app, and only then, the
 *   browser is trusted if she ticked "Trust this device for 90 days". A
 *   recovery code never trusts a device: it is the way in when the phone is
 *   lost, and a device trusted that way would outlast the emergency.
 * - Signing in this way counts as fresh authentication (D-088), as typing
 *   the password does (ConfirmPasswordOnSignIn).
 *
 * The trusted-device cookie is not read here: the challenge always needs a
 * code.
 */
final class TwoFactorChallengeController extends TwoFactorAuthenticatedSessionController
{
    public const PAUSED = 'Too many wrong codes have been typed for this account, so signing in with a code is paused. Please try again in :wait. You can still sign in with a passkey, or ask the person who looks after the site to reset your second step.';

    public function __construct(StatefulGuard $guard, private readonly TrustedDevices $trustedDevices)
    {
        parent::__construct($guard);
    }

    /**
     * @return mixed
     */
    public function store(TwoFactorLoginRequest $request)
    {
        $user = $request->challengedUser();

        if (! $user instanceof User
            || $user->isDisabled()
            || ! $user->hasAuthenticatorApp()
            || ! PendingSignIn::stillValid($request, $user)) {
            PendingSignIn::forget($request);

            return redirect()->route('login');
        }

        // The turn is taken before the code is checked (SignInLimits).
        if (! SignInLimits::reserveCode($user)) {
            $field = $request->filled('recovery_code') ? 'recovery_code' : 'code';

            throw ValidationException::withMessages([
                $field => [__(self::PAUSED, [
                    'wait' => WaitInWords::until(SignInLimits::codesPausedUntil($user)),
                ])],
            ])->redirectTo(route('two-factor.login'));
        }

        $usedRecoveryCode = false;

        if ($code = $request->validRecoveryCode()) {
            $user->replaceRecoveryCode($code);
            $usedRecoveryCode = true;
        } elseif (! $request->hasValidCode()) {
            SignInLimits::codeFailed($user);
            event(new TwoFactorAuthenticationFailed($user));

            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }

        SignInLimits::codeSucceeded($user);

        event(new ValidTwoFactorAuthenticationCodeProvided($user));

        PendingSignIn::forget($request);
        $this->guard->login($user, false);

        $request->session()->regenerate();
        $request->session()->passwordConfirmed();

        if ($usedRecoveryCode) {
            ActivityRecorder::record(ActivityAction::RecoveryCodeUsed, $user, $user->name, $user);
        } elseif ($request->boolean('trust_device')) {
            $this->trustedDevices->trust($user, $request);
        }

        return app(TwoFactorLoginResponse::class);
    }
}
