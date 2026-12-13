<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The two answers an emailed link (an invitation or a set-up link) gives
 * when it cannot be used here and now.
 */
final class LinkPages
{
    /**
     * One page for every reason a link cannot be used, so the page says
     * nothing about which: unknown, malformed, expired, used, cancelled,
     * replaced by a newer one, or no longer backed by whoever sent it.
     */
    public static function unusable(): Response
    {
        return Inertia::render('auth/link-unusable');
    }

    /**
     * Someone is signed in in this browser. The link is not looked at: it may
     * be for someone else, and acting on it would mix two people's sessions.
     */
    public static function signedIn(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('auth/link-signed-in', [
            'signedInAs' => $user instanceof User ? $user->name : '',
        ]);
    }
}
