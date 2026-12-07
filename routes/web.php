<?php

use App\Http\Controllers\Site\ArtworkController;
use App\Http\Controllers\Site\ContactController;
use App\Http\Controllers\Site\GalleryController;
use App\Http\Controllers\Site\HomeController;
use App\Http\Controllers\Site\PageController;
use App\Http\Controllers\StyleguideController;
use Illuminate\Support\Facades\Route;

// Public, themed pages. Their page components live in resources/js/pages/site/.
// What they may show is decided in App\Site (Phase 4 plan, section 3).
Route::middleware('themed')->group(function () {
    Route::get('/', HomeController::class)->name('home');
    Route::get('gallery', GalleryController::class)->name('gallery');
    Route::get('artwork/{slug}', ArtworkController::class)
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
        ->name('artwork.show');

    // Contact: her stored page with a form for a message (D-146). How
    // many may be sent is decided inside (App\Inquiries\ReceiveInquiry).
    Route::get('contact', [ContactController::class, 'show'])->name('contact');
    Route::post('contact', [ContactController::class, 'send'])->name('contact.send');

    Route::get('styleguide', [StyleguideController::class, 'index'])->name('styleguide');
    Route::get('styleguide/home', [StyleguideController::class, 'home'])->name('styleguide.home');
    Route::get('styleguide/page-motion/steps/{step}', [StyleguideController::class, 'pageMotionStep'])
        ->whereIn('step', ['1', '2', '3'])
        ->name('styleguide.page-motion.step');
    Route::get('styleguide/page-motion/{case}', [StyleguideController::class, 'pageMotion'])
        ->whereIn('case', ['forgetful', 'own'])
        ->name('styleguide.page-motion');
});

require __DIR__.'/studio.php';

// Her pages (/about, /{slug}) and the themed "not found" for every
// other address. A fallback route is matched only after every other route,
// whatever the order they were registered in, so it never stands in front
// of the studio, signing in, uploads or stored files (App\Support\ReservedPaths).
Route::fallback(PageController::class)->middleware('themed')->name('page');
