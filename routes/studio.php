<?php

use App\Enums\StudioPermission;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Studio\ArtworkController;
use App\Http\Controllers\Studio\HomeController;
use App\Http\Controllers\Studio\PageController;
use App\Http\Controllers\Studio\ReferenceController;
use App\Http\Controllers\Studio\SessionController;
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

        Route::get('/', HomeController::class)
            ->middleware($needs(StudioPermission::UseStudio))
            ->name('studio.home');

        Route::get('artwork', [ArtworkController::class, 'index'])
            ->middleware($needs(StudioPermission::ManageArtwork))
            ->name('studio.artwork.index');

        Route::prefix('pages')
            ->middleware($needs(StudioPermission::ManagePages))
            ->group(function () {
                Route::get('/', [PageController::class, 'index'])->name('studio.pages.index');
                Route::post('/', [PageController::class, 'store'])->name('studio.pages.store');
                Route::get('trash', [PageController::class, 'trash'])->name('studio.pages.trash');
                // Home's "Edit my About page".
                Route::get('about', [PageController::class, 'about'])->name('studio.pages.about');
            });

        // One page. save, publish and unpublish answer the editor's save
        // queue in JSON (App\Saving\RecordSaver), not as Inertia visits.
        Route::prefix('pages/{page}')
            ->middleware($needs(StudioPermission::ManagePages))
            ->whereNumber('page')
            ->group(function () {
                Route::get('edit', [PageController::class, 'edit'])->name('studio.pages.edit');
                Route::put('/', [PageController::class, 'save'])->name('studio.pages.save');
                Route::post('publish', [PageController::class, 'publish'])->name('studio.pages.publish');
                Route::post('unpublish', [PageController::class, 'unpublish'])->name('studio.pages.unpublish');
                Route::delete('/', [PageController::class, 'moveToTrash'])->name('studio.pages.move-to-trash');
                Route::post('restore', [PageController::class, 'restore'])->withTrashed()->name('studio.pages.restore');
            });

        // For an editor whose save was refused because she was signed out:
        // who is signed in now (JSON), and where "Sign in again" leads.
        Route::get('session', [SessionController::class, 'check'])
            ->middleware($needs(StudioPermission::UseStudio))
            ->name('studio.session');
        Route::get('signed-in-again', [SessionController::class, 'signedInAgain'])
            ->middleware($needs(StudioPermission::UseStudio))
            ->name('studio.signed-in-again');

        // Every shared studio part in every state, for review and the
        // browser tests. Not served in production, like /styleguide.
        Route::get('reference', ReferenceController::class)
            ->middleware($needs(StudioPermission::UseStudio))
            ->name('studio.reference');

        // My account: needs only to use the studio. Password, two-factor and
        // passkeys each need a recently confirmed password (plan section 9).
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

            Route::get('password', [SecurityController::class, 'editPassword'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('user-password.edit');
            Route::put('password', [SecurityController::class, 'update'])
                ->middleware([$needs(StudioPermission::UseStudio), 'throttle:6,1'])
                ->name('user-password.update');

            Route::get('two-factor', [SecurityController::class, 'editTwoFactor'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('two-factor.edit');

            Route::get('passkeys', [SecurityController::class, 'editPasskeys'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('passkey.edit');

            Route::inertia('appearance', 'studio/account/appearance')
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
        'enroll' => route('passkey.edit'),
        'manage' => route('passkey.edit'),
    ]);
})->name('well-known.passkeys');
