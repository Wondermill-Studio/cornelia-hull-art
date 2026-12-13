<?php

use App\Http\Controllers\PaymentMessageController;
use App\Payments\Gateways;
use Illuminate\Support\Facades\Route;

/*
 * Messages from the payment gateway (Phase 5 plan, section 6, "The
 * webhook"): the one address a gateway writes to.
 *
 * Loaded WITHOUT the `web` middleware group (bootstrap/app.php): no
 * session, no cookie, no form token. The sender is known only by the
 * signature on the message's exact bytes, which is checked before anything
 * in it is read or anything is written (PaymentMessageController).
 * Only messages whose signature fails are counted and limited, per
 * network address; one whose signature holds never is.
 *
 * One address per gateway, by the name stored with its checkouts:
 * /payments/stripe/messages is the address to give Stripe. The fake
 * gateway's address does not exist in production: it is not registered
 * there, and App\Payments\Gateways refuses to make a fake gateway there
 * whatever asks.
 *
 * For work package 4: the fake gateway's payment page, where a visitor
 * "pays" in development and in the browser tests, is to be served at
 * /fake-gateway/pay/{reference} (the address FakeGateway gives for a
 * page), likewise never in production. It pays or declines through
 * App\Payments\Fake\FakeGatewayControl and posts the signed message here.
 * `fake-gateway`, `cart`, `checkout` and `order` are reserved for it
 * (App\Support\ReservedPaths).
 */
Route::post('payments/{gateway}/messages', PaymentMessageController::class)
    ->whereIn('gateway', app()->environment('production') ? [Gateways::STRIPE] : [Gateways::STRIPE, Gateways::FAKE])
    ->name('payments.messages');
