<?php

namespace App\Security;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Notifications\SignInPaused;
use App\Support\ActivityRecorder;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits on guessing, per account, on top of the per-minute limits of the
 * routes (the "login" limiter: five a minute per address and IP; Fortify's
 * "two-factor" limiter: five a minute per waiting sign-in).
 *
 * Addresses. Sign-in and "forgot password" take only printable ASCII
 * addresses. The database compares addresses with utf8mb4_unicode_ci, which
 * ignores characters such as U+200B, so "corn​elia@…" would find Cornelia
 * while counting as a different address for the per-minute limit. Such an
 * address is refused before any lookup, and every limiter keys on the
 * address with anything outside printable ASCII taken out, so a respelling
 * counts against the same address and IP.
 *
 * Wrong passwords: twenty an hour per account, whatever the IP or spelling.
 * Past that, the password is not checked for that account until the hour
 * (counted from the first wrong one) is over, except from a browser holding
 * a trusted-device cookie of that account. Passkeys are unaffected. Unknown
 * addresses are counted the same way under the address, so the limit says
 * nothing about which addresses have accounts.
 *
 * Wrong codes (app or recovery): twenty a day per account. Past that, the
 * challenge refuses every code until the day (counted from the first wrong
 * one) is over or an owner resets her two-factor sign-in; a passkey still
 * signs in. The first wrong code of each quarter of an hour is written in
 * the activity log; a wrong code means the right password was typed.
 *
 * When either limit is reached, it is logged and she is emailed, once.
 */
final class SignInLimits
{
    public const PASSWORD_FAILURES = 20;

    public const PASSWORD_WINDOW_SECONDS = 3600;

    public const CODE_FAILURES = 20;

    public const CODE_WINDOW_SECONDS = 86400;

    private const CODE_BURST_SECONDS = 900;

    /**
     * Printable ASCII only (space to tilde).
     */
    public static function isAcceptableAddress(mixed $email): bool
    {
        return is_string($email) && preg_match('/\A[\x20-\x7E]+\z/', $email) === 1;
    }

    /**
     * The address as the limiters see it: lower case, with everything
     * outside printable ASCII removed.
     */
    public static function addressKey(mixed $email): string
    {
        return strtolower((string) preg_replace('/[^\x20-\x7E]/', '', is_string($email) ? $email : ''));
    }

    // Passwords.

    public static function passwordPaused(?User $account, mixed $email): bool
    {
        return RateLimiter::tooManyAttempts(self::passwordKey($account, $email), self::PASSWORD_FAILURES);
    }

    public static function passwordPausedUntil(?User $account, mixed $email): CarbonInterface
    {
        return now()->addSeconds(RateLimiter::availableIn(self::passwordKey($account, $email)));
    }

    public static function passwordFailed(?User $account, mixed $email): void
    {
        $key = self::passwordKey($account, $email);
        $count = RateLimiter::hit($key, self::PASSWORD_WINDOW_SECONDS);

        if ($account !== null && $count === self::PASSWORD_FAILURES) {
            self::paused($account, 'password', now()->addSeconds(RateLimiter::availableIn($key)));
        }
    }

    // Codes.

    public static function codesPaused(User $user): bool
    {
        return RateLimiter::tooManyAttempts(self::codeKey($user), self::CODE_FAILURES);
    }

    public static function codesPausedUntil(User $user): CarbonInterface
    {
        return now()->addSeconds(RateLimiter::availableIn(self::codeKey($user)));
    }

    public static function codeFailed(User $user): void
    {
        $key = self::codeKey($user);
        $count = RateLimiter::hit($key, self::CODE_WINDOW_SECONDS);

        if (Cache::add('sign-in-code-burst:'.$user->getKey(), true, self::CODE_BURST_SECONDS)) {
            ActivityRecorder::record(
                ActivityAction::WrongSignInCode,
                $user,
                sprintf('%s: a wrong code was typed after the right password', $user->name),
                null,
            );
        }

        if ($count === self::CODE_FAILURES) {
            self::paused($user, 'code', now()->addSeconds(RateLimiter::availableIn($key)));
        }
    }

    /**
     * After an owner resets her two-factor sign-in: codes may be tried again.
     */
    public static function clearCodes(User $user): void
    {
        RateLimiter::clear(self::codeKey($user));
    }

    /**
     * After her password is reset or changed: whoever was guessing it, or
     * knew the old one and was guessing codes, has nothing left to use.
     */
    public static function clearAfterNewPassword(User $user): void
    {
        RateLimiter::clear(self::codeKey($user));
        RateLimiter::clear(self::passwordKey($user, null));
    }

    private static function passwordKey(?User $account, mixed $email): string
    {
        return $account !== null
            ? 'sign-in-password:account:'.$account->getKey()
            : 'sign-in-password:address:'.self::addressKey($email);
    }

    private static function codeKey(User $user): string
    {
        return 'sign-in-code:account:'.$user->getKey();
    }

    /**
     * @param  'password'|'code'  $kind
     */
    private static function paused(User $user, string $kind, CarbonInterface $until): void
    {
        ActivityRecorder::record(
            ActivityAction::SignInPaused,
            $user,
            sprintf(
                '%s: signing in with %s paused until %s, after %d wrong tries',
                $user->name,
                $kind === 'password' ? 'the password' : 'a code',
                $until->format('j F Y, g:i a T'),
                $kind === 'password' ? self::PASSWORD_FAILURES : self::CODE_FAILURES,
            ),
            null,
        );

        $user->notify(new SignInPaused($kind, $until));
    }
}
