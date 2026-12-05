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
 * Bound in place of Laravel's in bootstrap/app.php, and built as Laravel
 * builds its own in AppServiceProvider::register.
 */
class StartSession extends LaravelStartSession
{
    /**
     * Routes whose address carries a token: the emailed links of
     * routes/studio.php, Fortify's password-reset page and email
     * verification link, and the confirmation link of an email change.
     *
     * None of them is ever gone back to with back() or a failed
     * validation's redirect: the first two and the last two only redirect,
     * and the reset form's failures redirect explicitly to the reset page
     * (bootstrap/app.php, PasswordResetFailure).
     */
    public const SECRET_ADDRESSES = [
        'invitation.open',
        'set-up.open',
        'password.reset',
        'verification.verify',
        'email-change.confirm',
    ];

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
