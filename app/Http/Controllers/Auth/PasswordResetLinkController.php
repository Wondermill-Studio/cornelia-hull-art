<?php

namespace App\Http\Controllers\Auth;

use App\Security\SignInLimits;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

use function Illuminate\Support\defer;

/**
 * "Forgot your password?" (POST /forgot-password), bound in place of
 * Fortify's controller. Whatever the address, known, unknown, disabled,
 * throttled or not plain ASCII, the answer is the same success message, so
 * the form cannot be used to learn who has an account (D-087). The link is
 * sent after the response has gone, so the time taken says nothing either.
 *
 * Limits, counted before anything is looked up: ten requests a minute per
 * IP, and three an hour per address (taken as the sign-in limiters take it,
 * SignInLimits::addressKey). Past either, nothing is sent and the answer is
 * the same. The password broker's own one-a-minute limit still applies.
 */
final class PasswordResetLinkController extends FortifyPasswordResetLinkController
{
    /** True whatever the address (Laravel's own "We have emailed…" is not). */
    public const ANSWER = 'If that email address has a studio account, a link to choose a new password is on its way. It may take a few minutes. If nothing comes, look in your junk mail folder too.';

    public const PER_IP_PER_MINUTE = 10;

    public const PER_ADDRESS_PER_HOUR = 3;

    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        $email = $request->input(Fortify::email());
        $ipKey = 'forgot-password:ip:'.$request->ip();
        $addressKey = 'forgot-password:address:'.SignInLimits::addressKey($email);

        $allowed = SignInLimits::isAcceptableAddress($email)
            && ! RateLimiter::tooManyAttempts($ipKey, self::PER_IP_PER_MINUTE)
            && ! RateLimiter::tooManyAttempts($addressKey, self::PER_ADDRESS_PER_HOUR);

        RateLimiter::hit($ipKey, 60);
        RateLimiter::hit($addressKey, 3600);

        if ($allowed) {
            $address = strtolower((string) $email);

            defer(fn () => $this->broker()->sendResetLink([Fortify::email() => $address]));
        }

        return app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => self::ANSWER]);
    }
}
