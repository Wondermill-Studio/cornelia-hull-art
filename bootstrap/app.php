<?php

use App\Http\Middleware\ApplySiteTheme;
use App\Http\Middleware\ConfirmSubmissions;
use App\Http\Middleware\EnsureCanUseStudio;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SignOutDisabledAccounts;
use App\Http\Middleware\StartSession;
use App\Http\ProblemPages;
use App\Http\Responses\PasswordResetFailure;
use App\Site\ThemedNotFound;
use App\Support\Themes;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Photograph files arrive outside the `web` group, so without a
        // session or its lock (routes/uploads.php).
        then: function (): void {
            Route::group([], __DIR__.'/../routes/uploads.php');
            // /robots.txt and /sitemap.xml: no session either.
            Route::group([], __DIR__.'/../routes/crawlers.php');
            // Messages from the payment gateway: no session, no form token.
            Route::group([], __DIR__.'/../routes/payments.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // `submission` holds only an id the page chose, for the page to read
        // (ConfirmSubmissions); `site_theme` holds only a visitor's chosen
        // public theme slug (Themes::COOKIE).
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', ConfirmSubmissions::COOKIE, Themes::COOKIE]);

        $middleware->alias([
            'themed' => ApplySiteTheme::class,
            'studio' => EnsureCanUseStudio::class,
        ]);

        // Keeps tokens in emailed links out of the stored session.
        $middleware->web(replace: [
            LaravelStartSession::class => StartSession::class,
        ]);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SignOutDisabledAccounts::class,
            ConfirmSubmissions::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Never kept as old input after a failed form: the reset form's
        // token would otherwise be stored in the session.
        $exceptions->dontFlash(['token']);

        // A failed "Choose a new password" form goes back to the reset page
        // explicitly: that page's address holds the reset token, so it is
        // not kept as "the previous address" (App\Http\Middleware\StartSession).
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if ($request->routeIs('password.update') && $exception->redirectTo === null) {
                $exception->redirectTo(PasswordResetFailure::url($request));
            }

            return null;
        });

        // "Not found" on the public site is a themed page, the same for an
        // address that never existed and for a draft, hidden or trashed
        // piece or page (Phase 4 plan, section 3). Only on themed routes
        // (the public pages and the fallback), only for pages, not files.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            return ThemedNotFound::render($request);
        });

        // Her pages are served by a GET fallback route (routes/web.php),
        // which matches every address; any other method at an address that
        // only the fallback matches is still "not found" (404), as it was
        // before there was a fallback, not "method not allowed" (405).
        $exceptions->map(function (MethodNotAllowedHttpException $exception) {
            return ThemedNotFound::onlyTheFallbackMatches(request())
                ? new NotFoundHttpException($exception->getMessage(), $exception)
                : $exception;
        });

        // A save sent after the session expired fails the form-token check
        // before it reaches the sign-in check. Answer it as what it is,
        // signed out (401), so the editor's save queue asks her to sign in
        // again; a stale token with a live session stays 419, which the
        // queue recovers from by itself (App\Saving\RecordSaver).
        $exceptions->render(function (HttpException $exception, Request $request) {
            if ($exception->getStatusCode() !== 419
                || ! $exception->getPrevious() instanceof TokenMismatchException
                || ! $request->expectsJson()
                || $request->user() !== null) {
                return null;
            }

            return response()->json([
                'outcome' => 'signed_out',
                'message' => 'You have been signed out.',
            ], 401);
        });

        // What a person sees when a request is refused or fails: a page in
        // the studio's or the sign-in frame where there is one, and a
        // fresh form token with "this page had been open too long", so
        // that sending again works (App\Http\ProblemPages; the plain pages
        // are resources/views/errors).
        $exceptions->respond(
            fn (Response $response, Throwable $exception, Request $request) => ProblemPages::respond($response, $exception, $request),
        );
    })->create();
