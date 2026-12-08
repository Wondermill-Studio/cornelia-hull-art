<?php

namespace App\Http\Middleware;

use App\Enums\StudioPermission;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The studio group's own gate: the person may use the studio at all. Each
 * route in the group also names the permission it needs, with Spatie's
 * PermissionMiddleware (tests/Feature/Access/StudioRouteAccessTest.php fails
 * for any route that does not).
 */
class EnsureCanUseStudio
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->holds(StudioPermission::UseStudio), 403);

        return $next($request);
    }
}
