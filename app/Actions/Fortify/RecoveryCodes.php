<?php

namespace App\Actions\Fortify;

/**
 * Recovery codes are shown once: right after the authenticator app is set
 * up, or after new codes are made, and not again. The two actions that make
 * codes allow one showing in the session; RecoveryCodeController uses it up.
 * Lost before they were written down? Make new ones.
 */
final class RecoveryCodes
{
    private const SESSION_KEY = 'two_factor.show_recovery_codes';

    public static function allowShowingOnce(): void
    {
        $request = request();

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, true);
        }
    }

    public static function takeShowing(): bool
    {
        $request = request();

        return $request->hasSession() && $request->session()->pull(self::SESSION_KEY, false) === true;
    }
}
