<?php

namespace App\Security;

use Illuminate\Http\Request;

/**
 * "This browser has just opened an emailed link": the link's hash, kept in
 * the session, for an invitation (App\Http\Controllers\Auth\InvitationController)
 * or a set-up link (App\Security\SetUpLinks).
 *
 * The hash is a capability: whoever holds the session may accept the
 * invitation, or sign in to the account with its password alone. So before
 * it is stored, the session gets a new id and the old one is destroyed. A
 * session someone planted in the browser beforehand (a cookie set from a
 * sibling subdomain, or injected into a plain-HTTP answer) is left with
 * nothing: the capability lives only under the new id, which only this
 * browser has.
 *
 * It is good for MINUTES after opening; then the link has to be opened again.
 */
final class OpenedLink
{
    public const MINUTES = 60;

    public static function remember(Request $request, string $key, string $hash): void
    {
        $request->session()->regenerate(true);
        $request->session()->put($key, ['hash' => $hash, 'opened_at' => now()->getTimestamp()]);
    }

    /**
     * The hash opened in this browser in the last MINUTES, or null.
     */
    public static function recall(Request $request, string $key): ?string
    {
        $opened = $request->session()->get($key);

        if (! is_array($opened)
            || ! is_string($opened['hash'] ?? null)
            || ! is_int($opened['opened_at'] ?? null)
            || now()->getTimestamp() - $opened['opened_at'] > self::MINUTES * 60) {
            return null;
        }

        return $opened['hash'];
    }

    public static function forget(Request $request, string $key): void
    {
        $request->session()->forget($key);
    }
}
