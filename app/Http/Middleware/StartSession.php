<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel's session middleware, with five changes.
 *
 * 1. It does not remember the address of a request whose address holds a
 *    secret. After every GET, Laravel keeps the full address in the session
 *    as "the previous URL" (for back() and validation redirects). For an
 *    emailed link, /invitation/{token} or /set-up/{token}, that would write
 *    the token into the session, which is stored in the database
 *    (config/session.php).
 *
 * 2. Requests of one session run one at a time (config/session.php,
 *    `block`). One that cannot have its turn in time is answered "try
 *    again" (503), before anything is read or written.
 *
 * 3. A request in the background (a fetch that asks for JSON, or an Inertia
 *    prefetch) leaves flashed data for the next page. A refused form flashes
 *    its errors for the page it redirects to; the editor's autosave or the
 *    session check, landing in between, would otherwise use them up, and the
 *    page would take the refusal for a success.
 *
 * 4. A request that waited while another request of the same browser
 *    replaced the session (signing in or out, opening an emailed link) is
 *    answered "try again" instead of being run in the ended session. Run,
 *    it would send the browser the old session's cookie after the new one,
 *    and undo the sign-in.
 *
 * 5. A private picture only reads the session (READ_ONLY_ROUTES; D-288).
 *    It needs nothing from it but who is signed in, so it does not wait for
 *    the session's turn, never writes it back and sends no cookie: neither
 *    the session's nor a form token that another request may have replaced
 *    meanwhile. "Remember me" is not read, as signing in from it would
 *    replace the session. Authentication and permissions are checked as
 *    for any studio request; a session that has ended, expired or been
 *    replaced is simply not found, so the picture is refused.
 *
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
        // A buyer's own page for her order (App\Http\Controllers\Shop\OrderController).
        'order.show',
        'order.check',
        'order.pay',
        'order.cancel',
        // A requester's own page, and a quote's invitation to pay
        // (App\Http\Controllers\Shop\RequestPageController, QuoteController).
        'request.show',
        'quote.show',
        'quote.pay',
        'quote.cancel',
    ];

    /**
     * The private picture routes (routes/studio.php: a photograph's sizes
     * and its source download, for pieces, series and pages). A test holds
     * this list to the routes PhotoController serves files from.
     */
    public const READ_ONLY_ROUTES = [
        'studio.artwork.photos.size',
        'studio.artwork.photos.source',
        'studio.series.photos.size',
        'studio.series.photos.source',
        'studio.pages.photos.size',
        'studio.pages.photos.source',
    ];

    /** Request attribute: this request's session is read, never written. */
    private const READS_ONLY = 'session_reads_only';

    /** What she reads when a request could not have its turn. */
    public const TRY_AGAIN = 'The studio was still busy with something else you were doing, so this was not done. Nothing was changed. Please go back to the page you were on and try again.';

    /** Cache key prefix: the session with this id was just replaced by a new one. */
    private const REPLACED = 'session-replaced:';

    /**
     * How long a replaced session is remembered: longer than any request
     * that was waiting for its turn when it was replaced can still wait.
     */
    private const REPLACED_SECONDS = 60;

    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next)
    {
        if ($this->sessionConfigured() && in_array($request->route()?->getName(), self::READ_ONLY_ROUTES, true)) {
            return $this->handleReadOnly($request, $next);
        }

        return parent::handle($request, $next);
    }

    /** Whether this request's session is only read (change 5). */
    public static function readsOnly(Request $request): bool
    {
        return $request->attributes->get(self::READS_ONLY) === true;
    }

    /**
     * Change 5: the session is read as it stands, with no turn, no garbage
     * collection, no "previous address", no write and no cookie.
     */
    private function handleReadOnly(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::READS_ONLY, true);

        $request->cookies->remove(Auth::guard('web')->getRecallerName());

        $request->setLaravelSession($this->startSession($request, $this->getSession($request)));

        $response = $next($request);

        foreach ($response->headers->getCookies() as $cookie) {
            $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
        }

        Cookie::flushQueuedCookies();

        return $response;
    }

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

    /**
     * @param  Session  $session
     */
    protected function handleRequestWhileBlocking(Request $request, $session, Closure $next)
    {
        try {
            return parent::handleRequestWhileBlocking($request, $session, $next);
        } catch (LockTimeoutException) {
            return $this->tryAgain($request);
        }
    }

    /**
     * @param  Session  $session
     */
    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        if ($this->replacedWhileWaiting($request, $session)) {
            return $this->tryAgain($request);
        }

        return parent::handleStatefulRequest($request, $session, $next);
    }

    /**
     * @param  Request  $request
     */
    protected function saveSession($request)
    {
        $session = $this->manager->driver();
        $arrivedWith = $request->cookies->get($session->getName());

        if ($this->inBackground($request)) {
            $session->reflash();
        }

        parent::saveSession($request);

        if (is_string($arrivedWith) && $arrivedWith !== $session->getId()) {
            $this->cache($this->manager->blockDriver())->put(self::REPLACED.$arrivedWith, true, self::REPLACED_SECONDS);
        }
    }

    /**
     * Whether the session this request came with was replaced, and ended, by
     * another request of the same browser while this one waited. That
     * request's answer gave the browser the new session already.
     *
     * Only a session replaced moments ago counts: one ended any other way
     * (expired, or ended from another device) is simply gone, and the
     * request goes ahead signed out, as before.
     *
     * @param  Session  $session
     */
    private function replacedWhileWaiting(Request $request, $session): bool
    {
        $id = $request->cookies->get($session->getName());

        return is_string($id)
            && $this->cache($this->manager->blockDriver())->has(self::REPLACED.$id)
            && $session->getHandler()->read($id) === '';
    }

    /**
     * A fetch that asks for JSON (the save queue, the session check, passkey
     * and two-factor set-up), or an Inertia prefetch. Inertia visits, forms
     * and page loads are not: they are the pages flashed data is for.
     */
    private function inBackground(Request $request): bool
    {
        return $request->prefetch()
            || ($request->expectsJson() && ! $request->hasHeader('X-Inertia'));
    }

    /**
     * Answered before the session is read, so nothing is written and no
     * cookie is sent. In JSON for a fetch: the editor's save queue counts a
     * 503 as "not saved yet" and sends the same save again. A plain page
     * otherwise; an Inertia form shows it over the page, and what she typed
     * stays in the form underneath.
     */
    private function tryAgain(Request $request): Response
    {
        $headers = ['Retry-After' => '1', 'Cache-Control' => 'no-store'];

        if ($request->expectsJson()) {
            return response()->json(['message' => self::TRY_AGAIN], 503, $headers);
        }

        return response()->view('try-again', ['message' => self::TRY_AGAIN], 503, $headers);
    }
}
