<?php

namespace App\Actions\Fortify;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Support\ActivityRecorder;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;

/**
 * Finishing the authenticator app's set-up with a correct code
 * (POST /user/confirmed-two-factor-authentication, after fresh
 * authentication). Bound in place of Fortify's action. Logged, and the new
 * recovery codes may be shown, once (RecoveryCodes).
 */
final class ConfirmTwoFactorAuthentication extends FortifyConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  string|null  $code
     */
    public function __invoke($user, $code)
    {
        $wasConfirmed = $user instanceof User && $user->hasAuthenticatorApp();

        parent::__invoke($user, $code);

        if ($user instanceof User && ! $wasConfirmed) {
            RecoveryCodes::allowShowingOnce();

            ActivityRecorder::record(ActivityAction::TwoFactorEnabled, $user, $user->name, $user);
        }
    }
}
