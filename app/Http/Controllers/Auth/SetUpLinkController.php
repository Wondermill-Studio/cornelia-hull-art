<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\SetUpLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * The set-up link emailed after an owner's reset, from "Send a new set-up
 * link", or printed by the console commands (App\Security\SetUpLinks).
 *
 * open(): /set-up/{token}. If the link is live, this browser may now sign in
 * with the password to that account once (the session remembers the link's
 * hash, not the token), and she is sent to the sign-in page with a note
 * saying so. Otherwise, or if someone is already signed in here, she is sent
 * to /set-up, which says why the link did nothing. Either way the token
 * leaves the address bar at once. Opening uses nothing up: the link is used
 * when she signs in.
 */
class SetUpLinkController extends Controller
{
    public const OPENED = 'Thank you. Now sign in with your email address and password, and you will be taken to set up the second step of your sign-in.';

    public function open(Request $request, string $token): RedirectResponse
    {
        $opened = $request->user() === null && SetUpLinks::open($request, $token);

        return InvitationController::private($opened
            ? to_route('login', status: 303)->with('status', self::OPENED)
            : to_route('set-up.show', status: 303));
    }

    public function show(Request $request): Response
    {
        return $request->user() !== null ? LinkPages::signedIn($request) : LinkPages::unusable();
    }
}
