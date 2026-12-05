<?php

namespace App\Http\Middleware;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;

/**
 * Laravel's session middleware, except that it does not remember the
 * address of a request whose address holds a secret.
 *
 * After every GET, Laravel keeps the full address in the session as "the
 * previous URL" (for back() and validation redirects). For an emailed link,
 * /invitation/{token} or /set-up/{token}, that would write the token into
 * the session, which is stored in the database (config/session.php).
 * Those two addresses only ever redirect, so nothing needs to come back to
 * them. Bound in place of Laravel's in bootstrap/app.php.
 */
class StartSession extends LaravelStartSession
{
    /** Routes whose address carries a token (routes/studio.php). */
    public const SECRET_ADDRESSES = ['invitation.open', 'set-up.open'];

    /**
     * @param  Session  $session
     */
    protected function storeCurrentUrl(Request $request, $session)
    {
        if (in_array($request->route()?->getName(), self::SECRET_ADDRESSES, true)) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }
}
