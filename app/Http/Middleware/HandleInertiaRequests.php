<?php

namespace App\Http\Middleware;

use App\Enums\StudioPermission;
use App\Enums\UserRole;
use App\Models\User;
use App\Security\MailOnlyTo;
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
     * belongs to. A client-side visit across that line then becomes a full
     * page load and the root view is rendered afresh. A visitor's change of
     * theme is not one: the site's pages share one version (D-212).
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        $theme = ApplySiteTheme::themeOf($request);

        if ($theme === null) {
            return parent::version($request).'|studio';
        }

        // Dev `?theme=` previews still rebuild the root view cleanly; normal
        // public visits share one `site` version so live theme switches keep
        // Inertia page transitions without a 409 reload (D-212).
        if (is_string($request->query('theme')) && ! app()->isProduction()) {
            return parent::version($request).'|'.$theme->slug;
        }

        return parent::version($request).'|site';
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
            'siteThemes' => fn (): array => ApplySiteTheme::themeOf($request) !== null ? app(Themes::class)->pickerOptions() : [],
            // Never on a public page, for the same reason as `auth`.
            'mailToListedOnly' => fn (): bool => ApplySiteTheme::themeOf($request) === null && $this->tellsOfMailList($request),
        ];
    }

    /**
     * What a public page is told about who is looking: nothing. Not even the
     * studio's roles or the names of its permissions; the public layout and
     * its components read none of them.
     *
     * @return array{user: null}
     */
    private static function nobody(): array
    {
        return ['user' => null];
    }

    /**
     * Whether the studio's frame says that this site only sends email to
     * listed addresses (App\Security\MailOnlyTo, for a private staging
     * site): only with a list, and only to an owner or administrator, who
     * are the ones who invite people. Who is on the list is never shared.
     * Always shared, true or false: shared values outlive a request where
     * the application does (tests, a long-running server), so one left out
     * would keep the last person's answer.
     */
    private function tellsOfMailList(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User
            && ! $user->isDisabled()
            && in_array($user->studioRole(), [UserRole::Owner, UserRole::Administrator], true)
            && app(MailOnlyTo::class)->isOn();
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
