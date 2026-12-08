<?php

namespace App\Site;

use App\Http\Middleware\ApplySiteTheme;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public site's "not found" page, in the active theme, with status
 * 404. Used for every address on a themed route that has nothing public to
 * show (bootstrap/app.php). Requests outside the public site (the studio's
 * own routes, JSON) and requests for files (an address whose last part has
 * a file extension) keep the framework's plain answer.
 */
final class ThemedNotFound
{
    public static function render(Request $request): ?Response
    {
        if (ApplySiteTheme::themeOf($request) === null || $request->expectsJson() || self::looksLikeAFile($request)) {
            return null;
        }

        return app(PublicPage::class)
            ->render('site/not-found', 'Not found', null)
            ->toResponse($request)
            ->setStatusCode(404);
    }

    /**
     * Whether no route but the fallback (her pages, GET only) has this
     * address, whatever the method.
     */
    public static function onlyTheFallbackMatches(Request $request): bool
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! $route->isFallback && $route->matches($request, includingMethod: false)) {
                return false;
            }
        }

        return true;
    }

    private static function looksLikeAFile(Request $request): bool
    {
        $last = basename($request->path());

        return str_contains($last, '.') && $last !== '.well-known';
    }
}
