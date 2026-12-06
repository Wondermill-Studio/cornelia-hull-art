<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnableTwoFactorAuthentication;

/**
 * Starting to set up the authenticator app (POST /user/two-factor-authentication,
 * after fresh authentication). Bound in place of Fortify's action.
 *
 * Fortify's version, asked with `force`, would replace the secret of an app
 * that is already set up and confirmed, keeping it "confirmed" with a secret
 * no app holds yet. Here a confirmed app is left alone: to change it, turn it
 * off (which has its own rules) and set it up again.
 */
final class EnableTwoFactorAuthentication extends FortifyEnableTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  bool  $force
     */
    public function __invoke($user, $force = false)
    {
        if ($user instanceof User && $user->hasAuthenticatorApp()) {
            return;
        }

        parent::__invoke($user, $force);
    }
}
