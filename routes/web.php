<?php

use App\Http\Controllers\Shop\CartController;
use App\Http\Controllers\Shop\CheckoutController;
use App\Http\Controllers\Shop\FakeGatewayController;
use App\Http\Controllers\Shop\OrderController;
use App\Http\Controllers\Shop\QuoteController;
use App\Http\Controllers\Shop\RequestPageController;
use App\Http\Controllers\Site\ArtworkController;
use App\Http\Controllers\Site\CommissionController;
use App\Http\Controllers\Site\ContactController;
use App\Http\Controllers\Site\GalleryController;
use App\Http\Controllers\Site\HomeController;
use App\Http\Controllers\Site\MadeToOrderController;
use App\Http\Controllers\Site\PageController;
use App\Http\Controllers\Site\SeriesRequestController;
use App\Http\Controllers\Site\ThemeManifestController;
use App\Http\Controllers\StyleguideController;
use App\Shop\ShopAddresses;
use Illuminate\Support\Facades\Route;

// Public theme asset manifest for zero-reload theme switching (D-212).
Route::get('themes/{slug}/manifest', ThemeManifestController::class)
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('themes.manifest');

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

    // The shop (Phase 5, work package 4; docs/adding-pages.md). With the
    // shop off, the cart and checkout answer "not found", as they did
    // before there was a shop. An order's page is honoured either way.
    // Made to order (work package 6): the series on the site, and one
    // series. There while a series is on the site, shop on or off.
    Route::get('made-to-order', [MadeToOrderController::class, 'index'])->name('made-to-order');
    Route::get('made-to-order/{slug}', [MadeToOrderController::class, 'show'])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
        ->name('made-to-order.show');

    // "Ask for one": the request form of a series that Cornelia agrees
    // first (work package 7). Nothing is paid here. How many may be sent
    // is decided inside, with the Contact form's own limits.
    Route::get('made-to-order/{slug}/request', [SeriesRequestController::class, 'show'])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
        ->name('made-to-order.request');
    Route::post('made-to-order/{slug}/request', [SeriesRequestController::class, 'send'])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
        ->name('made-to-order.request.send');

    // Commissions: her words and the guided request form, while "Take
    // commission requests" is on in Site settings (D-172).
    Route::get('commissions', [CommissionController::class, 'show'])->name('commissions');
    Route::post('commissions', [CommissionController::class, 'send'])->name('commissions.send');

    // The requester's own page for her request, and a quote's invitation
    // to pay. Each address is the secret (the controllers).
    Route::get(ShopAddresses::REQUEST_PATH.'/{token}', [RequestPageController::class, 'show'])->where('token', '[A-Za-z0-9]{64}')->name('request.show');
    Route::get(ShopAddresses::QUOTE_PATH.'/{token}', [QuoteController::class, 'show'])->where('token', '[A-Za-z0-9]{64}')->name('quote.show');
    Route::post(ShopAddresses::QUOTE_PATH.'/{token}/pay', [QuoteController::class, 'pay'])->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:quote-pay')->name('quote.pay');
    Route::post(ShopAddresses::QUOTE_PATH.'/{token}/cancel', [QuoteController::class, 'cancel'])->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:order-cancel')->name('quote.cancel');

    Route::get(ShopAddresses::CART_PATH, [CartController::class, 'show'])->name('cart');
    Route::post('cart/items', [CartController::class, 'add'])->name('cart.add');
    Route::patch('cart/items/{line}', [CartController::class, 'update'])->where('line', '[a-z0-9]{12}')->name('cart.update');
    Route::delete('cart/items/{line}', [CartController::class, 'remove'])->where('line', '[a-z0-9]{12}')->name('cart.remove');
    Route::put('cart/items/{line}/note', [CartController::class, 'note'])->where('line', '[a-z0-9]{12}')->name('cart.note');
    Route::post('checkout', [CheckoutController::class, 'start'])->name('checkout.start');
    // Nothing is shown at /checkout: someone who lands there belongs at her cart.
    Route::get('checkout', [CartController::class, 'instead'])->name('checkout');

    // The buyer's own page for her order. The address is the secret
    // (App\Http\Middleware\StartSession::SECRET_ADDRESSES).
    Route::get(ShopAddresses::ORDER_PATH.'/{token}', [OrderController::class, 'show'])->where('token', '[A-Za-z0-9]{64}')->name('order.show');
    Route::post(ShopAddresses::ORDER_PATH.'/{token}/check', [OrderController::class, 'check'])->where('token', '[A-Za-z0-9]{64}')->name('order.check');
    // Each press may ask the payment provider for a page.
    Route::post(ShopAddresses::ORDER_PATH.'/{token}/pay', [OrderController::class, 'pay'])->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:order-pay')->name('order.pay');
    // "Cancel this order", for the buyer of an order that is not paid:
    // each press asks the payment provider to close its page.
    Route::post(ShopAddresses::ORDER_PATH.'/{token}/cancel', [OrderController::class, 'cancel'])->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:order-cancel')->name('order.cancel');

    // FAKE. The fake gateway's payment page: never in production, and
    // only while the fake gateway is the one taking payment
    // (FakeGatewayController).
    if (! app()->environment('production')) {
        Route::get('fake-gateway/pay/{reference}', [FakeGatewayController::class, 'show'])->where('reference', '[A-Za-z0-9_]{1,64}')->name('fake-gateway.pay');
        Route::post('fake-gateway/pay/{reference}', [FakeGatewayController::class, 'act'])->where('reference', '[A-Za-z0-9_]{1,64}')->name('fake-gateway.act');
    }

    Route::get('styleguide', [StyleguideController::class, 'index'])->name('styleguide');
    Route::get('styleguide/home', [StyleguideController::class, 'home'])->name('styleguide.home');
    // An experiment for the owner's eye (AU-42); not in production.
    Route::get('styleguide/featured-comparison', [StyleguideController::class, 'featuredComparison'])->name('styleguide.featured-comparison');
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
