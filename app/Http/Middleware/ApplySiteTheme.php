<?php

namespace App\Http\Middleware;

use App\Support\Theme;
use App\Support\Themes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks a route as part of the public, themed site.
 *
 * The root view then renders the theme's data-theme attribute, colour
 * scheme, stylesheet and fonts, so the first paint is already themed.
 * Studio routes go without it and keep the neutral palette and the
 * visitor's light/dark preference.
 */
class ApplySiteTheme
{
    public function __construct(private readonly Themes $themes) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $theme = $this->themes->forRequest($request);

        $request->attributes->set(Theme::class, $theme);

        return $next($request);
    }

    /**
     * The theme a browser that asks for dark pages puts in its place before
     * the page is drawn, or null where there is none to put
     * (Themes::darkForRequest()).
     */
    public static function darkThemeOf(Request $request): ?Theme
    {
        return self::themeOf($request) === null ? null : app(Themes::class)->darkForRequest($request);
    }

    /**
     * The theme applied to this request, or null on studio routes.
     */
    public static function themeOf(Request $request): ?Theme
    {
        $theme = $request->attributes->get(Theme::class);

        return $theme instanceof Theme ? $theme : null;
    }
}
