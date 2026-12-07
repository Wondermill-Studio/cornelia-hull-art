<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Payment gateway
    |--------------------------------------------------------------------------
    |
    | Which implementation of App\Payments\PaymentGateway takes payment:
    | "stripe" or "fake". Left empty, it is "stripe" where a Stripe secret
    | key is set and "fake" where none is.
    |
    | The fake gateway takes no money and needs no keys. It cannot be used
    | in production, whatever this says: there, with no key set, the shop
    | simply cannot take payment (App\Payments\Gateways).
    |
    */

    'gateway' => env('SHOP_GATEWAY'),

    /*
    |--------------------------------------------------------------------------
    | Stripe
    |--------------------------------------------------------------------------
    |
    | Keys live in Doppler only (docs/secrets.md). Test-mode keys everywhere
    | but production; no live transaction is authorised yet (D-164).
    |
    */

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | The fake gateway
    |--------------------------------------------------------------------------
    |
    | It signs its messages as a real gateway does, so that checking the
    | signature is exercised. The secret it signs with is made from the
    | application key unless one is given here; it protects nothing real.
    | `tolerance_seconds` is how old a signed message may be.
    |
    | `max_transaction_level`: the shop never calls a gateway with a database
    | transaction open (D-165). Set to a number, the fake gateway refuses a
    | call made deeper inside transactions than that: tests set it to the
    | depth they themselves run at. Null: not checked.
    |
    */

    'fake' => [
        'secret' => env('SHOP_FAKE_GATEWAY_SECRET'),
        'tolerance_seconds' => 300,
        'max_transaction_level' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Checkout
    |--------------------------------------------------------------------------
    |
    | page_minutes:    how long a payment page stays open: a minute more
    |                  than 30, the shortest Stripe is understood to allow
    |                  (to be confirmed from its documentation with work
    |                  package 8), so that a request that takes a moment
    |                  to arrive is not refused for asking too little.
    | close_margin_minutes: how long after that the site begins closing a
    |                  page it has not heard about (plan section 5).
    | give_up_minutes: how long a checkout may stay "starting" (a payment
    |                  page that may exist, unrecorded) before the
    |                  reconciliation run takes the visitor to have given
    |                  up: it then recovers the page and closes it. Until
    |                  then her own retry is what recovers it.
    | attention_after_minutes: how long after its closing time a checkout
    |                  may stay unsettled (the gateway cannot be reached)
    |                  before the order is brought to the studio's
    |                  attention. Nothing is released on time alone.
    | country:         the one country orders are shipped to (D-164).
    |
    | An empty value counts as not set.
    |
    */

    'checkout' => [
        'page_minutes' => max(1, (int) (env('SHOP_CHECKOUT_PAGE_MINUTES') ?: 31)),
        'close_margin_minutes' => max(0, (int) (env('SHOP_CHECKOUT_CLOSE_MARGIN_MINUTES') ?: 5)),
        'give_up_minutes' => max(1, (int) (env('SHOP_CHECKOUT_GIVE_UP_MINUTES') ?: 5)),
        'attention_after_minutes' => max(1, (int) (env('SHOP_ATTENTION_AFTER_MINUTES') ?: 120)),
        'country' => 'US',
    ],

    /*
    |--------------------------------------------------------------------------
    | Messages from the gateway, and the reconciliation run
    |--------------------------------------------------------------------------
    |
    | messages.per_minute: how many messages one network address may post
    |                  in a minute to the address the gateway writes to.
    | messages.max_bytes: a message longer than this is refused unread.
    | reconcile.batch: how many messages, and how many checkouts of each
    |                  kind, one run of `shop:reconcile` takes up; the
    |                  rest wait for the next run, a minute later.
    | reconcile.message_grace_seconds: a stored message this young is left
    |                  to the request that is applying it.
    | reconcile.slow_retry_minutes: how often a checkout is asked about
    |                  once it has stayed unsettled past
    |                  checkout.attention_after_minutes; until then, each run.
    |
    */

    'messages' => [
        'per_minute' => max(1, (int) (env('SHOP_MESSAGES_PER_MINUTE') ?: 300)),
        'max_bytes' => 262144,
    ],

    'reconcile' => [
        'batch' => 50,
        'message_grace_seconds' => 30,
        'slow_retry_minutes' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tax
    |--------------------------------------------------------------------------
    |
    | Who works out the tax of an order: "none", or "gateway" for the
    | payment provider on its own page (App\Payments\TaxStrategy). What tax
    | is owed is not decided (D-168); "none" is a setting for building and
    | testing, not a decision to charge none.
    |
    */

    'tax' => [
        'strategy' => env('SHOP_TAX_STRATEGY', 'none'),
    ],

];
