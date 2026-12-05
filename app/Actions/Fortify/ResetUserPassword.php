<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Fortify;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * A disabled account is never sent a link (User::sendPasswordResetNotification),
     * and should a token exist anyway its password is not changed: the answer
     * is the one an invalid link gets. Even a reset password would not get a
     * disabled person in, since sign-in refuses them (FortifyServiceProvider).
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
    }
}
