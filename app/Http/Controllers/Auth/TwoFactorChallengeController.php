<?php

namespace App\Http\Controllers\Auth;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Security\TrustedDevices;
use App\Support\ActivityRecorder;
use Illuminate\Contracts\Auth\StatefulGuard;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Fortify's two-factor challenge (POST /two-factor-challenge), with three
 * additions. Bound in place of Fortify's controller (FortifyServiceProvider),
 * so its route, its "guest" middleware and its rate limit are Fortify's.
 *
 * - A person disabled, or whose authenticator app was turned off or reset,
 *   since they typed their password is sent back to sign in, told nothing.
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

        if (! $user instanceof User || $user->isDisabled() || ! $user->hasAuthenticatorApp()) {
            $request->session()->forget(['login.id', 'login.remember']);

            return redirect()->route('login');
        }

        $usedRecoveryCode = false;

        if ($code = $request->validRecoveryCode()) {
            $user->replaceRecoveryCode($code);
            $usedRecoveryCode = true;
        } elseif (! $request->hasValidCode()) {
            event(new TwoFactorAuthenticationFailed($user));

            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }

        event(new ValidTwoFactorAuthenticationCodeProvided($user));

        $this->guard->login($user, $request->remember());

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
