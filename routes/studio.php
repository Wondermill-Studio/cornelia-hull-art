<?php

use App\Enums\StudioPermission;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Middleware\SignOutDisabledAccounts;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Routing\RedirectController;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;

/*
 * The studio. Every route here is signed in, has a verified email, belongs to
 * an enabled person who may use the studio, and names the permission it
 * needs with PermissionMiddleware::using(). The route-by-role test
 * (tests/Feature/Access/StudioRouteAccessTest.php) fails for any that does
 * not, and walks each one as every role.
 */
Route::prefix('studio')
    ->middleware(['auth', SignOutDisabledAccounts::class, 'verified', 'studio'])
    ->group(function () {
        $needs = fn (StudioPermission $permission): string => PermissionMiddleware::using($permission);

        Route::inertia('/', 'studio/home')
            ->middleware($needs(StudioPermission::UseStudio))
            ->name('studio.home');

        // My account: needs only to use the studio.
        Route::prefix('account')->group(function () use ($needs) {
            Route::get('/', RedirectController::class)
                ->defaults('destination', '/studio/account/profile')
                ->defaults('status', 302)
                ->middleware($needs(StudioPermission::UseStudio));

            Route::get('profile', [ProfileController::class, 'edit'])
                ->middleware($needs(StudioPermission::UseStudio))
                ->name('profile.edit');
            Route::patch('profile', [ProfileController::class, 'update'])
                ->middleware($needs(StudioPermission::UseStudio))
                ->name('profile.update');

            Route::get('security', [SecurityController::class, 'edit'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('security.edit');
            Route::put('password', [SecurityController::class, 'update'])
                ->middleware([$needs(StudioPermission::UseStudio), 'throttle:6,1'])
                ->name('user-password.update');

            Route::inertia('appearance', 'settings/appearance')
                ->middleware($needs(StudioPermission::UseStudio))
                ->name('appearance.edit');
        });

        // Placeholders until work packages 10, 11 and 13 build these screens,
        // so the permission boundary is real and tested now.
        Route::inertia('site-settings', 'studio/site-settings')
            ->middleware($needs(StudioPermission::ManageSiteSettings))
            ->name('studio.site-settings');

        // Every action in People needs a fresh password or passkey (plan
        // section 9, "Accounts"): within config('auth.password_timeout').
        Route::prefix('people')
            ->middleware([$needs(StudioPermission::ManagePeople), 'password.confirm'])
            ->group(function () {
                Route::inertia('/', 'studio/people')->name('studio.people');
            });

        Route::inertia('activity', 'studio/activity')
            ->middleware($needs(StudioPermission::ViewActivity))
            ->name('studio.activity');
    });

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
