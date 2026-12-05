<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out and refuses a disabled person on any request, even if a session
 * or a "remember me" cookie survived the disabling. Runs on every web
 * request (bootstrap/app.php) and is named again on the studio group.
 */
class SignOutDisabledAccounts
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! $user->isDisabled()) {
            return $next($request);
        }

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson()) {
            abort(401, __('This account has been turned off. If you think it should not be, ask the person who looks after the site.'));
        }

        return redirect()->route('login')->with('status', __('This account has been turned off. If you think it should not be, ask the person who looks after the site.'));
    }
}
