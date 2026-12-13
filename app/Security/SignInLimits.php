<?php

namespace App\Security;

use App\Enums\ActivityAction;
use App\Models\TrustedDevice;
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
 * Every try takes its turn first (Allowance::take, one atomic step) and only
 * then is the password or code checked, so requests sent in parallel cannot
 * get more checks than the limit between them. A right answer gives its own
 * turn back (it was not a wrong guess) and nothing more: it never clears the
 * count. So her signing in does not lengthen a pause, and nobody, not even
 * someone who knows the password, can wipe out the wrong guesses counted
 * against her account by signing in. Only a new password (clearAfterNewPassword)
 * or the end of the window does.
 *
 * Wrong passwords: twenty an hour per account, whatever the IP or spelling.
 * Past that, the password is not checked for that account until the hour
 * (counted from the first wrong one) is over. Passkeys are unaffected.
 * Unknown addresses are counted the same way under the address, so the
 * limit says nothing about which addresses have accounts.
 *
 * A trusted device during the pause. A browser holding a trusted-device
 * cookie of that very account (TrustedDevices::current: her unexpired row,
 * found only after the account is known) may still have its password
 * checked, so that her own laptop still signs her in. Each device has
 * DEVICE_FAILURES_WHILE_PAUSED wrong passwords of its own for this, counted
 * under the device's row, whatever its IP. Its turn is taken before the
 * password is checked, like every other. When they are used up, the device
 * is no longer trusted (its row is deleted: whatever holds her cookie and
 * types wrong passwords is not to be trusted, and if it was her, the cost is
 * one code at her next sign-in), it is logged, and she is emailed. The cookie
 * never signs anyone in by itself: the password is always checked.
 *
 * Wrong codes (app or recovery): twenty a day per account. Past that, the
 * challenge refuses every code until the day (counted from the first wrong
 * one) is over or an owner resets her second step; a passkey still signs
 * in. The first wrong code of each quarter of an hour is written in the
 * activity log; a wrong code means the right password was typed.
 *
 * When a limit is reached, it is logged once, and she is emailed at most
 * once a day for each kind (MailAllowance).
 */
final class SignInLimits
{
    public const PASSWORD_FAILURES = 20;

    public const PASSWORD_WINDOW_SECONDS = 3600;

    public const DEVICE_FAILURES_WHILE_PAUSED = 3;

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
        return now()->addSeconds(Allowance::secondsLeft(self::passwordKey($account, $email)));
    }

    /**
     * Takes this try's turn before the password is checked. False: the
     * account is paused, so the password is not to be checked.
     */
    public static function reservePassword(?User $account, mixed $email): bool
    {
        return Allowance::take(self::passwordKey($account, $email), self::PASSWORD_WINDOW_SECONDS) <= self::PASSWORD_FAILURES;
    }

    /**
     * While the account is paused: takes a turn from this trusted device's
     * own few tries. False: they are used up.
     */
    public static function reserveDeviceWhilePaused(TrustedDevice $device): bool
    {
        return Allowance::take(self::deviceKey($device), self::PASSWORD_WINDOW_SECONDS) <= self::DEVICE_FAILURES_WHILE_PAUSED;
    }

    /**
     * The password was right: gives back the turns this try took.
     */
    public static function passwordSucceeded(?User $account, mixed $email, ?TrustedDevice $device = null): void
    {
        Allowance::giveBack(self::passwordKey($account, $email));

        if ($device !== null) {
            Allowance::giveBack(self::deviceKey($device));
        }
    }

    /**
     * The password was wrong: the turns taken stay counted. On reaching the
     * limit, the pause is logged and she is told; a trusted device whose own
     * tries are used up stops being trusted.
     */
    public static function passwordFailed(?User $account, mixed $email, ?TrustedDevice $device = null): void
    {
        $key = self::passwordKey($account, $email);

        if ($account !== null
            && Allowance::count($key) >= self::PASSWORD_FAILURES
            && Cache::add('sign-in-paused-noted:password:'.$account->getKey(), true, max(1, Allowance::secondsLeft($key)))) {
            self::paused($account, 'password', now()->addSeconds(Allowance::secondsLeft($key)));
        }

        if ($account !== null && $device !== null
            && Allowance::count(self::deviceKey($device)) >= self::DEVICE_FAILURES_WHILE_PAUSED) {
            self::stopTrusting($account, $device);
        }
    }

    // Codes.

    public static function codesPaused(User $user): bool
    {
        return RateLimiter::tooManyAttempts(self::codeKey($user), self::CODE_FAILURES);
    }

    public static function codesPausedUntil(User $user): CarbonInterface
    {
        return now()->addSeconds(Allowance::secondsLeft(self::codeKey($user)));
    }

    /**
     * Takes this try's turn before the code is checked. False: codes are
     * paused for this account, so the code is not to be checked.
     */
    public static function reserveCode(User $user): bool
    {
        return Allowance::take(self::codeKey($user), self::CODE_WINDOW_SECONDS) <= self::CODE_FAILURES;
    }

    /**
     * The code was right: gives back the turn this try took.
     */
    public static function codeSucceeded(User $user): void
    {
        Allowance::giveBack(self::codeKey($user));
    }

    public static function codeFailed(User $user): void
    {
        $key = self::codeKey($user);

        if (Cache::add('sign-in-code-burst:'.$user->getKey(), true, self::CODE_BURST_SECONDS)) {
            ActivityRecorder::record(
                ActivityAction::WrongSignInCode,
                $user,
                sprintf('%s: a wrong code was typed after the right password', $user->name),
                null,
            );
        }

        if (Allowance::count($key) >= self::CODE_FAILURES
            && Cache::add('sign-in-paused-noted:code:'.$user->getKey(), true, max(1, Allowance::secondsLeft($key)))) {
            self::paused($user, 'code', now()->addSeconds(Allowance::secondsLeft($key)));
        }
    }

    /**
     * After an owner resets her two-factor sign-in: codes may be tried again.
     */
    public static function clearCodes(User $user): void
    {
        RateLimiter::clear(self::codeKey($user));
        Cache::forget('sign-in-paused-noted:code:'.$user->getKey());
    }

    /**
     * After her password is reset or changed: whoever was guessing it, or
     * knew the old one and was guessing codes, has nothing left to use.
     */
    public static function clearAfterNewPassword(User $user): void
    {
        self::clearCodes($user);
        RateLimiter::clear(self::passwordKey($user, null));
        Cache::forget('sign-in-paused-noted:password:'.$user->getKey());
    }

    private static function passwordKey(?User $account, mixed $email): string
    {
        return $account !== null
            ? 'sign-in-password:account:'.$account->getKey()
            : 'sign-in-password:address:'.self::addressKey($email);
    }

    private static function deviceKey(TrustedDevice $device): string
    {
        return 'sign-in-password:device:'.$device->getKey();
    }

    private static function codeKey(User $user): string
    {
        return 'sign-in-code:account:'.$user->getKey();
    }

    /**
     * Wrong passwords from her trusted device while password sign-in was
     * paused: the device is no longer trusted. Once per device (the row is
     * gone afterwards; a request already past the check finds it gone).
     */
    private static function stopTrusting(User $user, TrustedDevice $device): void
    {
        if (TrustedDevice::query()->whereKey($device->getKey())->delete() === 0) {
            return;
        }

        ActivityRecorder::record(
            ActivityAction::DeviceRevoked,
            $user,
            sprintf(
                '%s: %s, no longer trusted: %d wrong passwords were typed on it while signing in with a password was paused',
                $user->name,
                $device->label,
                self::DEVICE_FAILURES_WHILE_PAUSED,
            ),
            null,
        );

        if (MailAllowance::forOutsider('sign-in-paused:device', $user, MailAllowance::SIGN_IN_NOTICES_PER_DAY, 'emails about a device no longer trusted')) {
            $user->notify(new SignInPaused('device', self::passwordPausedUntil($user, null), $device->label));
        }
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

        if (MailAllowance::forOutsider('sign-in-paused:'.$kind, $user, MailAllowance::SIGN_IN_NOTICES_PER_DAY, $kind === 'password' ? 'emails about a pause on password sign-in' : 'emails about a pause on code sign-in')) {
            $user->notify(new SignInPaused($kind, $until));
        }
    }
}
