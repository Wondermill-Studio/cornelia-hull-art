<?php

use App\Http\Middleware\ApplySiteTheme;
use App\Http\Middleware\ConfirmSubmissions;
use App\Http\Middleware\EnsureCanUseStudio;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SignOutDisabledAccounts;
use App\Http\Middleware\StartSession;
use App\Http\Responses\PasswordResetFailure;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Photograph files arrive outside the `web` group, so without a
        // session or its lock (routes/uploads.php).
        then: function (): void {
            Route::group([], __DIR__.'/../routes/uploads.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // `submission` holds only an id the page chose, for the page to read
        // (ConfirmSubmissions).
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', ConfirmSubmissions::COOKIE]);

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
    })->create();
