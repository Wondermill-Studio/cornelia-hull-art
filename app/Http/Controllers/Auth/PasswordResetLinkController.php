<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Security\Allowance;
use App\Security\MailAllowance;
use App\Security\SignInLimits;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Support\Responsable;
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
 * the same. The password broker's own one-a-minute limit still applies,
 * and a request it would refuse is not counted against the account.
 * Then, for an account, the daily allowances of emails anyone outside the
 * studio can cause (MailAllowance: five links a day per account, and the
 * site's own ceiling); past those too, nothing is sent and the answer is
 * the same.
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

        // Every request takes its turn under both, in one step each.
        $ipTurn = Allowance::take($ipKey, 60);
        $addressTurn = Allowance::take($addressKey, 3600);

        $allowed = SignInLimits::isAcceptableAddress($email)
            && $ipTurn <= self::PER_IP_PER_MINUTE
            && $addressTurn <= self::PER_ADDRESS_PER_HOUR;

        if ($allowed) {
            $address = strtolower((string) $email);

            defer(function () use ($address): void {
                // Before a token is made, so that a link held back does not
                // replace the last one she was sent.
                $account = User::query()->where('email', $address)->first();

                if ($account !== null && ! $account->isDisabled()) {
                    // The broker sends at most one link a minute (config
                    // auth.passwords throttle); one it would refuse takes
                    // nothing from her day's allowance.
                    $broker = $this->broker();

                    if ($broker instanceof PasswordBroker && $broker->getRepository()->recentlyCreatedToken($account)) {
                        return;
                    }

                    if (! MailAllowance::forOutsider('password-reset', $account, MailAllowance::PASSWORD_RESET_LINKS_PER_DAY, 'password reset emails')) {
                        return;
                    }
                }

                $this->broker()->sendResetLink([Fortify::email() => $address]);
            });
        }

        return app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => self::ANSWER]);
    }
}
