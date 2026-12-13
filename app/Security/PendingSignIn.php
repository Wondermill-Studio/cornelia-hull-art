<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * A password sign-in waiting for its code: Fortify keeps who it is in the
 * session (login.id) until the code is typed. That session belongs to a
 * guest, so RevokeAccess, which ends the person's own sessions, cannot see
 * it. So the wait carries a fingerprint of the person's credentials as they
 * were when the password was right, and the code is refused, back to the
 * password, if
 *
 * - the fingerprint no longer matches: the password changed or was reset,
 *   or RevokeAccess ran for any reason (it always replaces the remember
 *   token), or
 * - the wait is older than ten minutes.
 *
 * The fingerprint is an HMAC (SHA-256, keyed with the application key) of
 * the password hash and the remember token: it says nothing about either,
 * and only the server can make one.
 *
 * Laravel's sign-out (SessionGuard::logout) also replaces a non-empty
 * remember token, so signing out on another device while a code is pending
 * here sends this browser back to the password. That false refusal is
 * accepted: it costs her the password once more and opens nothing.
 */
final class PendingSignIn
{
    public const MAX_SECONDS = 600;

    private const KEYS = ['login.id', 'login.remember', 'login.fingerprint', 'login.started_at'];

    public static function start(Request $request, User $user): void
    {
        $request->session()->put([
            'login.fingerprint' => self::fingerprint($user),
            'login.started_at' => now()->getTimestamp(),
        ]);
    }

    public static function stillValid(Request $request, User $user): bool
    {
        $fingerprint = $request->session()->get('login.fingerprint');
        $startedAt = $request->session()->get('login.started_at');

        return is_string($fingerprint)
            && is_int($startedAt)
            && now()->getTimestamp() - $startedAt <= self::MAX_SECONDS
            && hash_equals(self::fingerprint($user), $fingerprint);
    }

    public static function forget(Request $request): void
    {
        $request->session()->forget(self::KEYS);
    }

    private static function fingerprint(User $user): string
    {
        return hash_hmac(
            'sha256',
            $user->getAuthPassword().'|'.($user->getRememberToken() ?? ''),
            (string) config('app.key'),
        );
    }
}
