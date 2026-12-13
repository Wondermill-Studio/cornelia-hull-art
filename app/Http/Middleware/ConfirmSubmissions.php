<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells a studio form, positively, that what it sent was done.
 *
 * An Inertia form's answer is a redirect, and a refusal's messages travel to
 * the next page in the session. A page that finds no messages cannot tell
 * "done" from "refused, and the messages did not arrive", and the second
 * would read as a success: "Saved", the typing replaced (the site settings
 * screen did exactly that). So a form that must not be wrong about it sends
 * an id of its own in the X-Submission header (resources/js/lib/submission.ts),
 * and when the request was carried out, without an error, the answer sets
 * the cookie `submission` to that id. The form believes a success only if
 * the cookie holds its id; otherwise it keeps what she typed and says it may
 * not have been saved.
 *
 * "Carried out" means: the route's controller gave an answer
 * (AppServiceProvider marks the request when the router prepares it, which
 * happens only for a controller that returned), nothing was thrown, and no
 * validation errors were flashed. A middleware that stops the request on
 * the way (a password to confirm first, a sign-in, a permission) is no
 * success.
 *
 * The cookie says nothing but an id the browser itself chose; it lives one
 * minute and is not encrypted (bootstrap/app.php), so the page can read it.
 */
class ConfirmSubmissions
{
    public const HEADER = 'X-Submission';

    public const COOKIE = 'submission';

    /** Request attribute: the route's controller answered. */
    public const ANSWERED = 'submission.answered';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $id = $request->header(self::HEADER);

        if ($request->isMethodSafe() || ! is_string($id) || ! Str::isUuid($id)) {
            return $response;
        }

        // A refusal (validation, permission, anything thrown) is rendered
        // with the exception attached; a success has none.
        $thrown = property_exists($response, 'exception') && $response->exception !== null;
        $flashedErrors = $request->hasSession()
            && in_array('errors', (array) $request->session()->get('_flash.new', []), true);

        if ($request->attributes->get(self::ANSWERED) === true
            && ! $thrown
            && ! $flashedErrors
            && ($response->isRedirection() || $response->isSuccessful())) {
            $response->headers->setCookie(Cookie::create(
                self::COOKIE,
                $id,
                now()->addMinute(),
                '/',
                config('session.domain'),
                config('session.secure'),
                false,
                false,
                Cookie::SAMESITE_LAX,
            ));
        }

        return $response;
    }
}
