<?php

use App\Http\Controllers\StyleguideController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// Public, themed pages. Their page components live in resources/js/pages/site/.
Route::middleware('themed')->group(function () {
    Route::get('styleguide', [StyleguideController::class, 'index'])->name('styleguide');
    Route::get('styleguide/home', [StyleguideController::class, 'home'])->name('styleguide.home');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
