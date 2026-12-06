<?php

namespace App\Actions\Fortify;

use App\Actions\People\RevokeAccess;
use App\Concerns\PasswordValidationRules;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Security\SignInLimits;
use App\Support\ActivityRecorder;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Fortify;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * Validate and reset the user's forgotten password.
     *
     * A disabled account is never sent a link (User::sendPasswordResetNotification),
     * and should a token exist anyway its password is not changed: the answer
     * is the one an invalid link gets. Even a reset password would not get a
     * disabled person in, since sign-in refuses them (FortifyServiceProvider).
     *
     * A reset ends every session of the person and forgets every device they
     * trusted (RevokeAccess): whoever had the old password, or a device, has
     * to start again. Two-factor still applies to the next sign-in.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        if ($user->isDisabled()) {
            throw ValidationException::withMessages([
                Fortify::email() => [__(PasswordBroker::INVALID_TOKEN)],
            ]);
        }

        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->forceFill([
            'password' => $input['password'],
        ])->save();

        ($this->revokeAccess)($user, RevocationReason::PasswordReset, actor: $user);
        SignInLimits::clearAfterNewPassword($user);

        ActivityRecorder::record(ActivityAction::PasswordChanged, $user, sprintf('%s: reset by email', $user->name), $user);
    }
}
