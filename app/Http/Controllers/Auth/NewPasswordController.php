<?php

namespace App\Http\Controllers\Auth;

use App\Security\Allowance;
use App\Security\SignInLimits;
use App\Support\WaitInWords;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\NewPasswordController as FortifyNewPasswordController;

/**
 * "Choose a new password" (POST /reset-password), bound in place of
 * Fortify's controller, with limits Fortify does not set: PER_IP_PER_MINUTE
 * tries a minute from one network address, and PER_ADDRESS_PER_HOUR an hour
 * for one email address (taken as the sign-in limiters take it,
 * SignInLimits::addressKey). Every try counts and takes its turn before
 * anything else, so the password broker's 200-millisecond timebox and the
 * password hashing behind it cannot be run faster than that. Past a limit
 * the form says so in words, and nothing is checked.
 *
 * The token itself cannot be guessed (64 random characters, an hour); these
 * keep the route from being hammered.
 */
final class NewPasswordController extends FortifyNewPasswordController
{
    public const PER_IP_PER_MINUTE = 5;

    public const PER_ADDRESS_PER_HOUR = 10;

    public function store(Request $request): Responsable
    {
        $ipKey = 'reset-password:ip:'.$request->ip();
        $addressKey = 'reset-password:address:'.SignInLimits::addressKey($request->input(Fortify::email()));

        $ipTurn = Allowance::take($ipKey, 60);
        $addressTurn = Allowance::take($addressKey, 3600);

        if ($ipTurn > self::PER_IP_PER_MINUTE || $addressTurn > self::PER_ADDRESS_PER_HOUR) {
            $seconds = max(
                $ipTurn > self::PER_IP_PER_MINUTE ? Allowance::secondsLeft($ipKey) : 0,
                $addressTurn > self::PER_ADDRESS_PER_HOUR ? Allowance::secondsLeft($addressKey) : 0,
            );

            throw ValidationException::withMessages([
                Fortify::email() => [__('Too many tries. Please wait :wait, then try again.', [
                    'wait' => WaitInWords::until(now()->addSeconds($seconds)),
                ])],
            ]);
        }

        return parent::store($request);
    }
}
