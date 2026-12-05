<?php

namespace App\Security;

use App\Enums\ActivityAction;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;

/**
 * "Trust this device for 90 days" (plan section 9, "Trusted devices";
 * decisions D-007 and D-065).
 *
 * After a correct code from the authenticator app, a person may trust the
 * browser. It is given a random 256-bit token in a cookie; the database keeps
 * only the token's SHA-256 hash. When that person next signs in with their
 * password on that browser, the extra code is skipped.
 *
 * A token never signs anyone in. It is read in exactly one place,
 * App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable, after the password
 * has been checked for a specific person, and it counts only if it matches an
 * unexpired row of that same person. Anything else (no cookie, a malformed
 * one, an unknown, expired or revoked token, someone else's) changes nothing:
 * the code is asked for as usual, and nothing says why.
 *
 * Why SHA-256 and not bcrypt: the token is 256 bits from random_bytes(), so
 * it cannot be guessed and a slow hash would add nothing but cost. A fast,
 * unsalted hash lets the row be found by an indexed lookup on the hash.
 *
 * Timing ("compared in constant time", plan section 9): there is one
 * comparison, the database's equality on token_hash, and it compares the
 * SHA-256 of what the browser sent, never the token. A timing side channel
 * on that comparison can at best reveal how many leading characters of the
 * attacker's own hash match a stored hash. Choosing a token whose hash has a
 * wanted prefix is a preimage problem, so that leaks nothing usable about
 * any real token: hashing first is what makes the lookup safe, and is the
 * usual design (as Sanctum's tokens). An extra hash_equals() over the row
 * the query had already matched on the same value added nothing and could
 * not be tested apart from the query, so it is not kept. The lookup's other
 * conditions (this person, unexpired) are each pinned by a test.
 *
 * The cookie: HttpOnly; Secure everywhere (no setting turns it off);
 * SameSite=Strict; host-only with Path=/, which the __Host- prefix makes the
 * browser enforce; encrypted by the EncryptCookies middleware like every
 * cookie. Its name follows the session cookie's, which already differs per
 * environment, so the development site and the browser-testing instance
 * (one host, different ports) never read each other's.
 */
final class TrustedDevices
{
    /** How long a device stays trusted, counted from when it was trusted. */
    public const DAYS = 90;

    private const TOKEN_BYTES = 32;

    /** 32 bytes in unpadded base64url: exactly 43 characters. */
    private const TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{43}\z/';

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function cookieName(): string
    {
        $base = Str::of((string) config('session.cookie'))->slug('_')->replaceEnd('_session', '');

        return '__Host-'.$base.'_trusted_device';
    }

    /**
     * Trusts the browser making this request for $user: stores the hash,
     * queues the cookie, logs it. Call only after a correct code from the
     * authenticator app, with $user signed in.
     */
    public function trust(User $user, Request $request): TrustedDevice
    {
        $token = self::newToken();
        $expiresAt = now()->addDays(self::DAYS);

        $device = TrustedDevice::query()->create([
            'user_id' => $user->getKey(),
            'token_hash' => self::hash($token),
            'label' => Str::limit(DeviceLabel::fromUserAgent($request->userAgent()), 100, ''),
            'ip_address' => $request->ip(),
            'expires_at' => $expiresAt,
        ]);

        Cookie::queue($this->cookie($token, (int) ceil(now()->diffInMinutes($expiresAt))));

        ActivityRecorder::record(
            ActivityAction::DeviceTrusted,
            $user,
            sprintf('%s: %s, until %s', $user->name, $device->label, $expiresAt->format('j F Y')),
            $user,
        );

        return $device;
    }

    /**
     * The trusted device this request's cookie names, if it is an unexpired
     * one of $user's; then its last use is noted (its expiry is not moved).
     * The only check that lets a code be skipped.
     */
    public function recognise(Request $request, User $user): ?TrustedDevice
    {
        $device = $this->find($request, $user);

        $device?->forceFill(['last_used_at' => now()])->save();

        return $device;
    }

    /**
     * The same check without noting a use: which of $user's devices, if any,
     * this browser is ("This device" in the list).
     */
    public function current(Request $request, User $user): ?TrustedDevice
    {
        return $this->find($request, $user);
    }

    /**
     * Revokes one of the person's own devices, and forgets the cookie if it
     * is this browser's. Logged.
     */
    public function revoke(User $user, TrustedDevice $device, Request $request): void
    {
        if ($device->user_id !== $user->getKey()) {
            return;
        }

        $isCurrent = $this->current($request, $user)?->is($device) ?? false;

        $device->delete();

        if ($isCurrent) {
            Cookie::queue($this->forgetCookie());
        }

        ActivityRecorder::record(
            ActivityAction::DeviceRevoked,
            $user,
            sprintf('%s: %s, no longer trusted, from My account', $user->name, $device->label),
            $user,
        );
    }

    /**
     * Deletes every trusted device of the person; returns how many. Called by
     * RevokeAccess, which logs it with the reason. Not logged here.
     */
    public function revokeAll(User $user): int
    {
        return TrustedDevice::query()->where('user_id', $user->getKey())->delete();
    }

    /**
     * A cookie that removes this browser's token.
     */
    public function forgetCookie(): SymfonyCookie
    {
        return $this->cookie('', -2628000);
    }

    private function find(Request $request, User $user): ?TrustedDevice
    {
        if ($user->isDisabled()) {
            return null;
        }

        $token = $request->cookie(self::cookieName());

        if (! is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        return TrustedDevice::query()
            ->where('user_id', $user->getKey())
            ->where('token_hash', self::hash($token))
            ->unexpired()
            ->first();
    }

    private function cookie(string $value, int $minutes): SymfonyCookie
    {
        return Cookie::make(
            self::cookieName(),
            $value,
            $minutes,
            path: '/',
            domain: null,
            secure: true,
            httpOnly: true,
            raw: false,
            sameSite: 'strict',
        );
    }
}
