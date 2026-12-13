<?php

use App\Http\Controllers\Site\SearchEngineController;
use Illuminate\Support\Facades\Route;

// What search engines ask for (App\Site\SearchEngines). Outside the `web`
// group (bootstrap/app.php): no session and no cookie. There is no file
// public/robots.txt: the web server would serve it instead of this.
Route::get('robots.txt', [SearchEngineController::class, 'robots'])->name('robots');
Route::get('sitemap.xml', [SearchEngineController::class, 'sitemap'])->name('sitemap');
