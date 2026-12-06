<?php

namespace App\Http\Middleware;

use App\Enums\StudioPermission;
use App\Models\User;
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
            // Resolved when the page is rendered, after the route's own
            // middleware: by then a public page is known by its theme. The
            // public site is given no one's account, role or permissions,
            // even when someone signed in to the studio is looking at it.
            'auth' => fn (): array => ApplySiteTheme::themeOf($request) !== null ? self::nobody() : $this->auth($request),
            'theme' => fn (): array => (ApplySiteTheme::themeOf($request) ?? app(Themes::class)->forRequest($request))->toInertia(),
        ];
    }

    /**
     * What a public page is told about who is looking: nothing.
     *
     * @return array{user: null, role: null, roleLabel: null, permissions: array<string, false>}
     */
    private static function nobody(): array
    {
        $permissions = [];

        foreach (StudioPermission::cases() as $permission) {
            $permissions[$permission->key()] = false;
        }

        return ['user' => null, 'role' => null, 'roleLabel' => null, 'permissions' => $permissions];
    }

    /**
     * The signed-in person, their role and what they may do, for the menu to
     * reflect. The server enforces every permission itself; these only decide
     * what is shown.
     *
     * @return array{user: User|null, role: string|null, roleLabel: string|null, permissions: array<string, bool>}
     */
    private function auth(Request $request): array
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;

        $permissions = [];

        foreach (StudioPermission::cases() as $permission) {
            $permissions[$permission->key()] = $user?->holds($permission) ?? false;
        }

        $role = $user?->isDisabled() ? null : $user?->studioRole();

        return [
            'user' => $user,
            'role' => $role?->value,
            'roleLabel' => $role?->label(),
            'permissions' => $permissions,
        ];
    }
}
