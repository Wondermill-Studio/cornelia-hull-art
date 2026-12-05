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
 * recovery codes may be shown, once (RecoveryCodes). When the app is the
 * account's first second factor, every other session is ended
 * (FactorEnrolment).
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

        $wasConfirmed = app(FactorEnrolment::class)->add($user, function () use ($user, $code): bool {
            $wasConfirmed = User::query()->whereKey($user->getKey())->whereNotNull('two_factor_confirmed_at')->exists();

            parent::__invoke($user, $code);

            return $wasConfirmed;
        });

        if (! $wasConfirmed) {
            RecoveryCodes::allowShowingOnce();

            ActivityRecorder::record(ActivityAction::TwoFactorEnabled, $user, $user->name, $user);
        }
    }
}
