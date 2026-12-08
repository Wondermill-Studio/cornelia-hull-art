<?php

namespace App\Actions\Fortify;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Security\FactorEnrolment;
use App\Support\ActivityRecorder;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;

/**
 * Finishing the authenticator app's set-up with a correct code
 * (POST /user/confirmed-two-factor-authentication, after fresh
 * authentication). Bound in place of Fortify's action. Logged, and the new
 * recovery codes may be shown, once (RecoveryCodes). The code is checked
 * inside FactorEnrolment, against the person's row as it is now; when the
 * app is the account's first second factor, every other session is ended.
 */
final class ConfirmTwoFactorAuthentication extends FortifyConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  string|null  $code
     */
    public function __invoke($user, $code)
    {
        if (! $user instanceof User) {
            parent::__invoke($user, $code);

            return;
        }

        // Checked against the secret stored now, on the locked row: the copy
        // the request loaded may predate an owner's reset or a new set-up.
        $wasConfirmed = app(FactorEnrolment::class)->add($user, function (User $locked) use ($code): bool {
            $wasConfirmed = $locked->two_factor_confirmed_at !== null;

            parent::__invoke($locked, $code);

            return $wasConfirmed;
        });

        if (! $wasConfirmed) {
            RecoveryCodes::allowShowingOnce();

            ActivityRecorder::record(ActivityAction::TwoFactorEnabled, $user, $user->name, $user);
        }
    }
}
