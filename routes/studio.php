<?php

use App\Enums\StudioPermission;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\SetUpLinkController;
use App\Http\Controllers\Settings\EmailController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\TrustedDeviceController;
use App\Http\Controllers\Studio\ActivityController;
use App\Http\Controllers\Studio\ArtworkController;
use App\Http\Controllers\Studio\CollectionController;
use App\Http\Controllers\Studio\CollectionCoverController;
use App\Http\Controllers\Studio\HomeController;
use App\Http\Controllers\Studio\InquiryController;
use App\Http\Controllers\Studio\InvitationController as StudioInvitationController;
use App\Http\Controllers\Studio\OrderController;
use App\Http\Controllers\Studio\PageController;
use App\Http\Controllers\Studio\PeopleController;
use App\Http\Controllers\Studio\PhotoController;
use App\Http\Controllers\Studio\ReferenceController;
use App\Http\Controllers\Studio\RequestController;
use App\Http\Controllers\Studio\SecureAccountController;
use App\Http\Controllers\Studio\SeriesController;
use App\Http\Controllers\Studio\SessionController;
use App\Http\Controllers\Studio\SiteSettingsController;
use App\Http\Controllers\Studio\SubjectController;
use App\Http\Middleware\EnsureSecondFactor;
use App\Http\Middleware\SignOutDisabledAccounts;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Routing\RedirectController;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;

/*
 * The studio. Every route here is signed in, has a verified email, belongs to
 * an enabled person who may use the studio and who has a second factor
 * (EnsureSecondFactor, D-065), and names the permission it needs with
 * PermissionMiddleware::using(). The route-by-role test
 * (tests/Feature/Access/StudioRouteAccessTest.php) fails for any that does
 * not, and walks each one as every role.
 */
Route::prefix('studio')
    ->middleware(['auth', SignOutDisabledAccounts::class, 'verified', 'studio', EnsureSecondFactor::class])
    ->group(function () {
        $needs = fn (StudioPermission $permission): string => PermissionMiddleware::using($permission);

        // Where a person without a second factor is held until she sets one
        // up: the only studio route EnsureSecondFactor lets her reach.
        Route::get('secure-your-account', SecureAccountController::class)
            ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
            ->name('studio.secure-account');

        Route::get('/', HomeController::class)
            ->middleware($needs(StudioPermission::UseStudio))
            ->name('studio.home');

        // Pieces (work packages 7 and 8). "Add a piece" opens the wizard
        // with no piece; the draft is made at her first step (store).
        Route::prefix('artwork')
            ->middleware($needs(StudioPermission::ManageArtwork))
            ->group(function () {
                Route::get('/', [ArtworkController::class, 'index'])->name('studio.artwork.index');
                Route::get('add', [ArtworkController::class, 'create'])->name('studio.artwork.create');
                Route::post('/', [ArtworkController::class, 'store'])->name('studio.artwork.store');
            });

        // One piece. save, publish, unpublish, archive and discard answer the
        // editor's save queue in JSON (App\Saving\RecordSaver), not as
        // Inertia visits. Nothing here deletes a piece for good (D-064).
        Route::prefix('artwork/{artwork}')
            ->middleware($needs(StudioPermission::ManageArtwork))
            ->whereNumber('artwork')
            ->group(function () {
                Route::get('edit', [ArtworkController::class, 'edit'])->name('studio.artwork.edit');
                Route::get('add', [ArtworkController::class, 'wizard'])->name('studio.artwork.wizard');
                Route::put('/', [ArtworkController::class, 'save'])->name('studio.artwork.save');
                Route::post('publish', [ArtworkController::class, 'publish'])->name('studio.artwork.publish');
                Route::post('unpublish', [ArtworkController::class, 'unpublish'])->name('studio.artwork.unpublish');
                Route::post('archive', [ArtworkController::class, 'archive'])->name('studio.artwork.archive');
                Route::post('discard', [ArtworkController::class, 'discard'])->name('studio.artwork.discard');
                Route::delete('/', [ArtworkController::class, 'moveToTrash'])->name('studio.artwork.move-to-trash');
                Route::post('restore', [ArtworkController::class, 'restore'])->withTrashed()->name('studio.artwork.restore');
            });

        // Made-to-order series (Phase 5, work package 6): the list in the
        // order the site shows them, and one series, built as a piece is.
        // Catalog content: whoever may change artwork may change them.
        Route::prefix('made-to-order')
            ->middleware($needs(StudioPermission::ManageArtwork))
            ->group(function () {
                Route::get('/', [SeriesController::class, 'index'])->name('studio.series.index');
                Route::post('/', [SeriesController::class, 'store'])->name('studio.series.store');
            });

        Route::prefix('made-to-order/{series}')
            ->middleware($needs(StudioPermission::ManageArtwork))
            ->whereNumber('series')
            ->group(function () {
                Route::get('edit', [SeriesController::class, 'edit'])->name('studio.series.edit');
                Route::put('/', [SeriesController::class, 'save'])->name('studio.series.save');
                Route::post('publish', [SeriesController::class, 'publish'])->name('studio.series.publish');
                Route::post('unpublish', [SeriesController::class, 'unpublish'])->name('studio.series.unpublish');
                Route::post('archive', [SeriesController::class, 'archive'])->name('studio.series.archive');
                Route::post('discard', [SeriesController::class, 'discard'])->name('studio.series.discard');
                Route::post('move', [SeriesController::class, 'move'])->name('studio.series.move');
                Route::delete('/', [SeriesController::class, 'moveToTrash'])->name('studio.series.move-to-trash');
                Route::post('restore', [SeriesController::class, 'restore'])->withTrashed()->name('studio.series.restore');
            });

        Route::prefix('pages')
            ->middleware($needs(StudioPermission::ManagePages))
            ->group(function () {
                Route::get('/', [PageController::class, 'index'])->name('studio.pages.index');
                Route::post('/', [PageController::class, 'store'])->name('studio.pages.store');
                Route::get('trash', [PageController::class, 'trash'])->name('studio.pages.trash');
                // Home's "Edit my About page".
                Route::get('about', [PageController::class, 'about'])->name('studio.pages.about');
            });

        // One page. save, publish, unpublish and discard answer the editor's save
        // queue in JSON (App\Saving\RecordSaver), not as Inertia visits.
        Route::prefix('pages/{page}')
            ->middleware($needs(StudioPermission::ManagePages))
            ->whereNumber('page')
            ->group(function () {
                Route::get('edit', [PageController::class, 'edit'])->name('studio.pages.edit');
                Route::put('/', [PageController::class, 'save'])->name('studio.pages.save');
                Route::post('publish', [PageController::class, 'publish'])->name('studio.pages.publish');
                Route::post('unpublish', [PageController::class, 'unpublish'])->name('studio.pages.unpublish');
                Route::post('discard', [PageController::class, 'discard'])->name('studio.pages.discard');
                Route::delete('/', [PageController::class, 'moveToTrash'])->name('studio.pages.move-to-trash');
                Route::post('restore', [PageController::class, 'restore'])->withTrashed()->name('studio.pages.restore');
            });

        // Photographs of a piece or a made-to-order series and pictures of a
        // page (work package 6):
        // JSON for the studio's photo field, the two private file routes, and
        // the upload ticket. The file itself goes to routes/uploads.php,
        // outside the session. Each kind of record needs its own permission.
        //
        // Nothing here changes how a photograph is arranged, described,
        // removed or restored: those travel in the piece's or page's own
        // save, so one on the site changes only at Save (D-129, D-133).
        // Only "try again" (making the sizes again) and the ticket write
        // anything; PhotoActionsTest holds the list.
        foreach ([
            'artwork' => ['artwork', StudioPermission::ManageArtwork, 'studio.artwork.photos'],
            'made-to-order' => ['series', StudioPermission::ManageArtwork, 'studio.series.photos'],
            'pages' => ['page', StudioPermission::ManagePages, 'studio.pages.photos'],
        ] as $prefix => [$parameter, $permission, $name]) {
            Route::prefix("{$prefix}/{{$parameter}}/photos")
                ->middleware($needs($permission))
                ->whereNumber($parameter)
                ->group(function () use ($name) {
                    Route::get('/', [PhotoController::class, 'index'])->name("{$name}.index");
                    Route::post('tickets', [PhotoController::class, 'ticket'])
                        ->middleware('throttle:photo-tickets')
                        ->name("{$name}.ticket");

                    Route::prefix('{photo}')->whereNumber('photo')->group(function () use ($name) {
                        Route::get('/', [PhotoController::class, 'show'])->name("{$name}.show");
                        Route::post('try-again', [PhotoController::class, 'tryAgain'])->name("{$name}.try-again");
                        Route::get('source', [PhotoController::class, 'source'])->name("{$name}.source");
                        Route::get('sizes/{size}', [PhotoController::class, 'size'])
                            ->where('size', '[a-z0-9-]+')
                            ->name("{$name}.size");
                    });
                });
        }

        // A piece's authored thumbnail: how its files stand, and "try
        // again". The definition itself travels in the piece's own save.
        Route::prefix('artwork/{artwork}/thumbnail')
            ->middleware($needs(StudioPermission::ManageArtwork))
            ->whereNumber('artwork')
            ->group(function () {
                Route::get('/', [PhotoController::class, 'thumbnail'])->name('studio.artwork.thumbnail.show');
                Route::post('try-again', [PhotoController::class, 'thumbnailTryAgain'])->name('studio.artwork.thumbnail.try-again');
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

        // My account: needs only to use the studio. The email address,
        // password, two-factor, passkeys and trusted devices each need fresh
        // authentication: a password or passkey confirmed within the last 15
        // minutes (plan section 9; D-088). Changing the password asks for the
        // current one instead.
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

            Route::get('email', [EmailController::class, 'show'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('account-email.show');
            Route::post('email', [EmailController::class, 'store'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class, 'throttle:studio-account-change'])
                ->name('account-email.store');
            Route::delete('email', [EmailController::class, 'destroy'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('account-email.destroy');

            Route::get('password', [SecurityController::class, 'editPassword'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('user-password.edit');
            Route::put('password', [SecurityController::class, 'update'])
                ->middleware([$needs(StudioPermission::UseStudio), 'throttle:studio-account-change'])
                ->name('user-password.update');

            Route::get('two-factor', [SecurityController::class, 'editTwoFactor'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('two-factor.edit');

            Route::get('passkeys', [SecurityController::class, 'editPasskeys'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('passkey.edit');

            Route::get('trusted-devices', [TrustedDeviceController::class, 'index'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('trusted-devices.index');
            Route::delete('trusted-devices', [TrustedDeviceController::class, 'destroyAll'])
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('trusted-devices.destroy-all');
            Route::delete('trusted-devices/{device}', [TrustedDeviceController::class, 'destroy'])
                ->whereNumber('device')
                ->middleware([$needs(StudioPermission::UseStudio), RequirePassword::class])
                ->name('trusted-devices.destroy');

            Route::inertia('appearance', 'studio/account/appearance')
                ->middleware($needs(StudioPermission::UseStudio))
                ->name('appearance.edit');
        });

        // "Make this the collection's cover", in a piece's editor: the same
        // change as in Site settings, for whoever may make it there (D-305).
        Route::prefix('artwork/{artwork}/collection-cover')
            ->middleware($needs(StudioPermission::ManageSiteSettings))
            ->whereNumber('artwork')
            ->group(function () {
                Route::get('/', [CollectionCoverController::class, 'show'])->name('studio.artwork.collection-cover.show');
                Route::put('/', [CollectionCoverController::class, 'update'])->name('studio.artwork.collection-cover.update');
            });

        // Site settings: the theme, the home page words and the contact email
        // (one Save), and the gallery's collections and subjects (each change
        // at once).
        Route::prefix('site-settings')
            ->middleware($needs(StudioPermission::ManageSiteSettings))
            ->group(function () {
                Route::get('/', [SiteSettingsController::class, 'show'])->name('studio.site-settings');
                Route::put('/', [SiteSettingsController::class, 'update'])->name('studio.site-settings.update');

                Route::post('subjects', [SubjectController::class, 'store'])->name('studio.site-settings.subjects.store');

                Route::prefix('subjects/{subject}')->whereNumber('subject')->group(function () {
                    Route::put('/', [SubjectController::class, 'update'])->name('studio.site-settings.subjects.update');
                    Route::post('move', [SubjectController::class, 'move'])->name('studio.site-settings.subjects.move');
                    Route::delete('/', [SubjectController::class, 'destroy'])->name('studio.site-settings.subjects.destroy');
                    Route::post('restore', [SubjectController::class, 'restore'])->withTrashed()->name('studio.site-settings.subjects.restore');
                });

                Route::post('collections', [CollectionController::class, 'store'])->name('studio.site-settings.collections.store');

                Route::prefix('collections/{collection}')->whereNumber('collection')->group(function () {
                    Route::put('/', [CollectionController::class, 'update'])->name('studio.site-settings.collections.update');
                    Route::post('move', [CollectionController::class, 'move'])->name('studio.site-settings.collections.move');
                    Route::put('home-page', [CollectionController::class, 'homePage'])->name('studio.site-settings.collections.home-page');
                    Route::get('covers', [CollectionCoverController::class, 'choices'])->name('studio.site-settings.collections.covers');
                    Route::put('cover', [CollectionController::class, 'cover'])->name('studio.site-settings.collections.cover');
                    Route::delete('/', [CollectionController::class, 'destroy'])->name('studio.site-settings.collections.destroy');
                    Route::post('restore', [CollectionController::class, 'restore'])->withTrashed()->name('studio.site-settings.collections.restore');
                });
            });

        // People: invitations, roles, disabling, the owner's reset of
        // two-factor (work package 11). Every page and action needs a fresh
        // password or passkey (plan section 9, "Accounts"): within
        // config('auth.password_timeout'). Who may do what to whom is decided
        // by App\Policies\UserPolicy inside the actions.
        Route::prefix('people')
            ->middleware([$needs(StudioPermission::ManagePeople), 'password.confirm'])
            ->group(function () {
                Route::get('/', [PeopleController::class, 'index'])->name('studio.people');

                Route::post('invitations', [StudioInvitationController::class, 'store'])
                    ->middleware('throttle:studio-people-email')
                    ->name('studio.people.invitations.store');
                Route::post('invitations/{invitation}/resend', [StudioInvitationController::class, 'resend'])
                    ->whereNumber('invitation')
                    ->middleware('throttle:studio-people-email')
                    ->name('studio.people.invitations.resend');
                Route::delete('invitations/{invitation}', [StudioInvitationController::class, 'cancel'])
                    ->whereNumber('invitation')
                    ->name('studio.people.invitations.cancel');

                Route::prefix('{person}')->whereNumber('person')->group(function () {
                    Route::put('role', [PeopleController::class, 'changeRole'])->name('studio.people.role');
                    Route::post('disable', [PeopleController::class, 'disable'])->name('studio.people.disable');
                    Route::post('enable', [PeopleController::class, 'enable'])->name('studio.people.enable');
                    Route::post('reset-two-factor', [PeopleController::class, 'resetTwoFactor'])->name('studio.people.reset-two-factor');
                    Route::post('set-up-link', [PeopleController::class, 'sendSetUpLink'])
                        ->middleware('throttle:studio-people-email')
                        ->name('studio.people.set-up-link');
                });
            });

        // Messages visitors sent through the Contact form (D-150): read,
        // and marked answered or not. Nothing here deletes or sends one.
        Route::prefix('messages')
            ->middleware($needs(StudioPermission::ManageInquiries))
            ->group(function () {
                Route::get('/', [InquiryController::class, 'index'])->name('studio.inquiries.index');

                Route::prefix('{inquiry}')->whereNumber('inquiry')->group(function () {
                    Route::get('/', [InquiryController::class, 'show'])->name('studio.inquiries.show');
                    Route::post('answered', [InquiryController::class, 'markHandled'])->name('studio.inquiries.handled');
                    Route::post('not-answered', [InquiryController::class, 'markWaiting'])->name('studio.inquiries.waiting');
                });
            });

        // Orders (Phase 5, work package 5): owners and administrators
        // only, since an order holds its buyer's details (D-164). Nothing
        // here moves money: refunds are made at the payment provider.
        Route::prefix('orders')
            ->middleware($needs(StudioPermission::ManageOrders))
            ->group(function () {
                Route::get('/', [OrderController::class, 'index'])->name('studio.orders.index');

                Route::prefix('{order}')->whereNumber('order')->group(function () {
                    Route::get('/', [OrderController::class, 'show'])->name('studio.orders.show');
                    Route::post('sent', [OrderController::class, 'send'])->name('studio.orders.send');
                    Route::delete('parcels/{shipment}', [OrderController::class, 'unsend'])->whereNumber('shipment')->name('studio.orders.unsend');
                    Route::post('cancel', [OrderController::class, 'cancel'])->name('studio.orders.cancel');
                    Route::post('end', [OrderController::class, 'end'])->name('studio.orders.end');
                    // Each press asks the payment provider.
                    Route::post('check', [OrderController::class, 'check'])->middleware('throttle:studio-order-check')->name('studio.orders.check');
                    Route::post('settled', [OrderController::class, 'settle'])->name('studio.orders.settle');
                    Route::put('note', [OrderController::class, 'note'])->name('studio.orders.note');

                    Route::prefix('items/{item}')->whereNumber('item')->group(function () {
                        Route::post('will-not-be-sent', [OrderController::class, 'decline'])->name('studio.orders.items.decline');
                        Route::post('will-be-sent', [OrderController::class, 'undecline'])->name('studio.orders.items.undecline');
                        Route::post('back-on-sale', [OrderController::class, 'putBack'])->name('studio.orders.items.put-back');
                    });
                });
            });

        // Requests and quotes (work package 7): what visitors asked for,
        // from a series or as a commission, and what was agreed. Owners
        // and administrators only, like orders: a request holds a
        // person's name and address (D-164, D-181).
        Route::prefix('requests')
            ->middleware($needs(StudioPermission::ManageOrders))
            ->group(function () {
                Route::get('/', [RequestController::class, 'index'])->name('studio.requests.index');

                Route::prefix('{request}')->whereNumber('request')->group(function () {
                    Route::get('/', [RequestController::class, 'show'])->name('studio.requests.show');
                    Route::put('note', [RequestController::class, 'note'])->name('studio.requests.note');
                    Route::put('quote', [RequestController::class, 'saveDraft'])->name('studio.requests.quote.save');
                    Route::delete('quote', [RequestController::class, 'discardDraft'])->name('studio.requests.quote.discard');
                    // Each of these two may ask the payment provider to close a page.
                    Route::post('quote/send', [RequestController::class, 'send'])->middleware('throttle:quote-send')->name('studio.requests.quote.send');
                    Route::post('quote/withdraw', [RequestController::class, 'withdraw'])->middleware('throttle:quote-send')->name('studio.requests.quote.withdraw');
                    // An invitation that never went, or could not be sent: again, with a new link.
                    Route::post('quote/invite', [RequestController::class, 'invite'])->middleware('throttle:quote-send')->name('studio.requests.quote.invite');
                    Route::post('decline', [RequestController::class, 'decline'])->name('studio.requests.decline');
                    Route::post('close', [RequestController::class, 'close'])->name('studio.requests.close');
                    Route::post('reopen', [RequestController::class, 'reopen'])->name('studio.requests.reopen');
                });
            });

        // Who changed what: read-only.
        Route::get('activity', [ActivityController::class, 'index'])
            ->middleware($needs(StudioPermission::ViewActivity))
            ->name('studio.activity');
    });

// The link sent to a new email address (App\Actions\Account\EmailChange). It
// works only signed, unexpired, and for the person who asked, signed in
// (EmailController::confirm). It sits outside the studio group because it is
// a link from an email rather than a studio page; a change can only be asked
// for from inside the studio, past every check of the group.
Route::get('account/email/confirm/{id}/{hash}', [EmailController::class, 'confirm'])
    ->middleware(['auth', SignOutDisabledAccounts::class, 'signed', 'throttle:studio-account-change'])
    ->whereNumber('id')
    ->name('email-change.confirm');

// Emailed links for people who cannot sign in yet (work package 11): an
// invitation, and the set-up link after an owner's reset. Outside the studio
// group because whoever opens them has no usable session. Each address with a
// token redirects at once to one without it. Rate-limited per network address
// (FortifyServiceProvider::configureRateLimiting).
Route::middleware('throttle:emailed-links')->group(function () {
    Route::get('invitation/{token}', [InvitationController::class, 'open'])->name('invitation.open');
    Route::get('invitation', [InvitationController::class, 'show'])->name('invitation.show');
    Route::get('set-up/{token}', [SetUpLinkController::class, 'open'])->name('set-up.open');
    Route::get('set-up', [SetUpLinkController::class, 'show'])->name('set-up.show');
});

Route::post('invitation', [InvitationController::class, 'accept'])
    ->middleware('throttle:accept-invitation')
    ->name('invitation.accept');

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('passkey.edit'),
        'manage' => route('passkey.edit'),
    ]);
})->name('well-known.passkeys');
