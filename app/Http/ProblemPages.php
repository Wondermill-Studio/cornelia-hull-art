<?php

namespace App\Http;

use App\Enums\StudioPermission;
use App\Http\Middleware\ApplySiteTheme;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What a person is shown when a request is refused or fails (D-163, the
 * design audit's AU-02). Every answer the exception handler renders passes
 * through `respond` (bootstrap/app.php).
 *
 * There are three presentations, and this class chooses only the second:
 *
 * 1. Plain pages that need nothing from the application
 *    (resources/views/errors): a server error, maintenance, and any refusal
 *    that arrives where no session or script can be assumed. Laravel picks
 *    them by status.
 * 2. A page in the studio's own frame, or in the sign-in frame, for a
 *    studio address that is refused (403), missing (404) or asked for too
 *    often (429): `studio/unavailable` for someone who may use the studio,
 *    `auth/unavailable` for anyone else. The public site's "not found" is
 *    App\Site\ThemedNotFound's.
 * 3. A notice over the page she is on, for a visit or a form that fails
 *    while the site is open in the browser (resources/js/lib/visit-problems.ts).
 *    It shows whenever the answer is not an Inertia page, so every answer
 *    to a request that changes something is left as it is here: the page
 *    stays, with what she typed, and nothing is sent again by itself.
 *
 * So only an answer to a reading request (GET, HEAD) is ever replaced, and
 * only for the three statuses above. One answer to a sending request is
 * changed, to the same end: a studio form sent by someone who has been
 * signed out meanwhile is answered "signed out" (401) and not with the way
 * to the sign-in page, which would replace her page and what she typed.
 * The notice then offers signing in again in a tab of its own.
 */
final class ProblemPages
{
    /** The statuses with a page in the studio's or the sign-in frame. */
    private const FRAMED = [403, 404, 429];

    public static function respond(Response $response, Throwable $exception, Request $request): Response
    {
        if ($exception instanceof AuthenticationException && self::sentFromAStudioPage($request)) {
            return new Response('You have been signed out.', 401, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $status = $response->getStatusCode();

        if ($status === 419) {
            self::renewFormToken($response, $request);
        }

        if (! in_array($status, self::FRAMED, true)
            || ! $request->isMethodSafe()
            || $request->expectsJson()
            || ! $request->hasSession()
            // The public site: "not found" is themed already, and nothing
            // else is refused there on a reading request.
            || ApplySiteTheme::themeOf($request) !== null
            || self::looksLikeAFile($request)) {
            return $response;
        }

        try {
            $page = self::framed($status, $request);
        } catch (Throwable $failure) {
            // Never make a refusal worse: the plain page still stands.
            report($failure);

            return $response;
        }

        foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'] as $header) {
            if ($response->headers->has($header)) {
                $page->headers->set($header, $response->headers->get($header));
            }
        }

        return $page;
    }

    /**
     * Something sent (not asked for) by a page of the studio that is open
     * in the browser: an Inertia visit that changes something. The editors'
     * saves answer in JSON and have their own "signed out"
     * (bootstrap/app.php, App\Saving\RecordSaver).
     */
    private static function sentFromAStudioPage(Request $request): bool
    {
        return ! $request->isMethodSafe()
            && $request->headers->has('X-Inertia')
            && ! $request->expectsJson()
            && $request->is('studio', 'studio/*');
    }

    /**
     * The page in the studio's frame for someone who may use the studio,
     * in the sign-in frame for anyone else. The exception may have been
     * thrown before the middleware that shares what every page needs had
     * its turn (a route middleware can run before it), so that is shared
     * here; sharing it twice changes nothing.
     */
    private static function framed(int $status, Request $request): Response
    {
        $middleware = app(HandleInertiaRequests::class);

        Inertia::version(fn () => $middleware->version($request));
        Inertia::setRootView($middleware->rootView($request));
        Inertia::share($middleware->share($request));

        $component = self::mayUseStudio($request) ? 'studio/unavailable' : 'auth/unavailable';

        return Inertia::render($component, ['status' => $status])
            ->toResponse($request)
            ->setStatusCode($status);
    }

    /**
     * Whether the studio's frame, with its menu, may be shown: only to
     * someone every gate of the studio group would let in
     * (routes/studio.php). A refusal can come before those gates have run.
     */
    private static function mayUseStudio(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User
            && ! $user->isDisabled()
            && $user->hasVerifiedEmail()
            && $user->holds(StudioPermission::UseStudio)
            && $user->hasSecondFactor();
    }

    /**
     * A form sent with a form token that is no longer the session's (the
     * session ended while the page stood open) is refused with 419 before
     * anything is read. The page in the browser shows a notice and keeps
     * what was typed; for "send it again" to work it needs the token of
     * the session as it is now. Any page load would give it that cookie
     * (Laravel's form-token middleware, on its way out); the refusal gives
     * it too. The cookie is readable only on this site, and a refused
     * request has done nothing, so this opens no door: a request forged
     * from another site still cannot read or send it.
     */
    private static function renewFormToken(Response $response, Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        /** @var array{lifetime: int|string, path: string, domain: ?string, secure: ?bool, same_site?: 'lax'|'strict'|'none'|null, partitioned?: ?bool} $config */
        $config = config('session');

        $response->headers->setCookie(new Cookie(
            'XSRF-TOKEN',
            $request->session()->token(),
            Carbon::now()->addMinutes((int) $config['lifetime']),
            $config['path'],
            $config['domain'],
            $config['secure'],
            false,
            false,
            $config['same_site'] ?? null,
            $config['partitioned'] ?? false,
        ));
    }

    /** An address whose last part has a file extension: a picture, a script. */
    private static function looksLikeAFile(Request $request): bool
    {
        $last = basename($request->path());

        return str_contains($last, '.') && $last !== '.well-known';
    }
}
