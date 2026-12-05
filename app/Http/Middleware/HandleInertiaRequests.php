<?php

namespace App\Http\Middleware;

use App\Support\Themes;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * The themed site and the studio load different stylesheets, fonts and
     * colour schemes in the root view, so the version names which one a page
     * belongs to. A client-side visit across that line (or to another theme)
     * then becomes a full page load and the root view is rendered afresh.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        $surface = ApplySiteTheme::themeOf($request)->slug ?? 'studio';

        return parent::version($request).'|'.$surface;
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'theme' => fn (): array => (ApplySiteTheme::themeOf($request) ?? app(Themes::class)->forRequest($request))->toInertia(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
