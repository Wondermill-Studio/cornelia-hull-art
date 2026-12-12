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
    | Keys live in Doppler only (docs/secrets.md), and are never logged.
    | No live transaction is authorised yet (D-164). docs/stripe.md says
    | what is built, from which pages of Stripe's documentation, and what
    | has not been verified against Stripe (all of it, until its checks
    | are done).
    |
    | secret:          the secret or restricted key (STRIPE_SECRET). A test
    |                  key begins sk_test_ or rk_test_; a live one sk_live_
    |                  or rk_live_.
    | mode:            "test" or "live" (STRIPE_MODE): which of Stripe's two
    |                  worlds this site means to be in. The key must be of
    |                  that world, or the shop cannot take payment and says
    |                  why. Outside production only test keys are accepted,
    |                  whatever this says. In production it has no default
    |                  and must be stated: "test" on staging, which runs as
    |                  production; "live" on the live site, once live
    |                  payments are authorised (App\Payments\Stripe\StripeConfig).
    | webhook_secret:  the signing secret of the endpoint Stripe posts its
    |                  messages to, /payments/stripe/messages
    |                  (STRIPE_WEBHOOK_SECRET; begins whsec_). Required.
    | webhook_secret_previous: the secret before it, while one is being
    |                  rolled (STRIPE_WEBHOOK_SECRET_PREVIOUS); Stripe keeps
    |                  an old secret active for up to 7 days. Otherwise empty.
    | webhook_tolerance_seconds: how old a signed message may be. Five
    |                  minutes, as Stripe's own libraries allow. Never zero.
    | payment_methods: the ways of paying a payment page may offer, by
    |                  Stripe's names. "card" is cards and the wallets that
    |                  pay by card at once. Nothing that settles later is to
    |                  be added without the owner's decision (D-164).
    | tax_code:        Stripe's tax code for what is sold, used only when
    |                  shop.tax.strategy is "gateway" (STRIPE_TAX_CODE).
    |                  Empty: the account's default.
    | lookup_pages:    how many pages of a hundred the site reads through
    |                  when it must find a payment page, or a payment's
    |                  refunds, in one of Stripe's lists. Past that the
    |                  answer is "not known", never "none".
    | key:             the publishable key. Not used: the buyer pays on
    |                  Stripe's own page.
    |
    | The version of Stripe's API is not a setting: it is the one the code
    | was written against (App\Payments\Stripe\StripeClient::API_VERSION).
    |
    */

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'mode' => env('STRIPE_MODE'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'webhook_secret_previous' => env('STRIPE_WEBHOOK_SECRET_PREVIOUS'),
        'webhook_tolerance_seconds' => 300,
        'payment_methods' => ['card'],
        'tax_code' => env('STRIPE_TAX_CODE'),
        'lookup_pages' => 5,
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
    | page_minutes:    how long a payment page stays open. Stripe takes
    |                  "anywhere from 30 minutes to 24 hours after Checkout
    |                  Session creation" (its documentation of `expires_at`,
    |                  read 8 December 2026), by its own clock. The default
    |                  is five minutes more than the least, so that a
    |                  request that takes a moment to arrive, from a
    |                  server whose clock is up to about four minutes
    |                  slow, is not refused for asking too little; a value
    |                  from the environment is held between 32 minutes
    |                  (two minutes to spare) and 23 hours 50 minutes for
    |                  the same reason at both ends. docs/stripe.md says
    |                  how far the clock may be out; `shop:check-gateway`
    |                  measures it.
    | pay_per_minute:  presses of "Go to the payment page" on one order's page,
    |                  and from one network address, in a minute.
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
        'pay_per_minute' => max(1, (int) (env('SHOP_ORDER_PAYS_PER_MINUTE') ?: 12)),
        'page_minutes' => min(1430, max(32, (int) (env('SHOP_CHECKOUT_PAGE_MINUTES') ?: 35))),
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
    | messages.refused_per_minute: how many messages whose signature fails
    |                  one network address may post in a minute before it
    |                  is answered 429 instead of 400. A message whose
    |                  signature holds is never counted and never limited:
    |                  nobody can use the limit to keep the gateway out.
    | messages.max_bytes: a message longer than this is refused unread.
    | reconcile.batch: how many messages, and how many checkouts of each
    |                  kind, one run of `shop:reconcile` takes up; the
    |                  rest wait for the next run, a minute later.
    | reconcile.message_grace_seconds: a stored message this young is left
    |                  to the request that is applying it.
    | reconcile.slow_retry_minutes: how often a checkout is asked about
    |                  once it has stayed unsettled past
    |                  checkout.attention_after_minutes; until then, each run.
    | reconcile.max_seconds, reconcile.max_asks: a run stops taking up new
    |                  work once it has run this long or asked the gateway
    |                  about this many things, and leaves the rest to the
    |                  next. With the gateway's own time limits below this
    |                  keeps a run well inside the ten minutes for which the
    |                  scheduler keeps a second one from starting, however
    |                  slow the gateway is.
    | reconcile.message_attention_attempts: a stored message that has
    |                  failed to apply this many times is brought to the
    |                  studio's attention (on its order, if that is known).
    | reconcile.refund_window_days, refund_check_hours, refund_batch: paid
    |                  orders are asked about again, slowly, so that a
    |                  refund or a dispute whose message never came is
    |                  still found: those paid within the window, each at
    |                  most once in so many hours, so many per run.
    | reconcile.on_demand_per_minute: how often one order may be checked
    |                  against the gateway on demand (the buyer's return
    |                  page, work package 4).
    |
    */

    'messages' => [
        'refused_per_minute' => max(1, (int) (env('SHOP_REFUSED_MESSAGES_PER_MINUTE') ?: 30)),
        'max_bytes' => 262144,
    ],

    'reconcile' => [
        'batch' => 50,
        'message_grace_seconds' => 30,
        'slow_retry_minutes' => 15,
        'max_seconds' => 40,
        'max_asks' => 150,
        'message_attention_attempts' => 5,
        'refund_window_days' => 120,
        'refund_check_hours' => 24,
        'refund_batch' => 10,
        'on_demand_per_minute' => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | Time limits on calls to the gateway
    |--------------------------------------------------------------------------
    |
    | Every call an implementation of App\Payments\PaymentGateway makes to
    | its provider is limited to these: how long to wait for a connection,
    | and for the whole answer. Short on purpose: a buyer is waiting, or
    | the reconciliation run is, and an unanswered call is simply "unknown"
    | and asked again. (The fake gateway makes no calls.)
    |
    */

    'gateway_timeouts' => [
        'connect_seconds' => 3,
        'total_seconds' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Holding without paying
    |--------------------------------------------------------------------------
    |
    | Pressing "Pay" holds an original for as long as its payment page is
    | open, for nothing. So that one visitor cannot hold the shop:
    |
    | max_unpaid:       how many unpaid orders one visitor may have waiting
    |                   at once. A further one is refused until one is paid
    |                   or runs out. An order that waits for the studio (it
    |                   needs attention) is not counted.
    | max_unpaid_per_address: the same, counted by network address. Twice
    |                   the visitor's number by default: one address is
    |                   often a household and sometimes an office or a
    |                   proxy, and two people there each with a full
    |                   allowance of unpaid orders must not stop each
    |                   other; one person with many cookies is stopped at
    |                   that number all the same.
    | cooldown_minutes: how long after an original was let go unpaid the
    |                   same visitor, or anyone at the same address, must
    |                   wait before holding that original again; anyone
    |                   else can buy it at once. By address this touches a
    |                   neighbour only if she wants the very piece that
    |                   was let go from her address minutes ago.
    | exemption_lookback_minutes: one order a buyer cancelled herself does
    |                   not start that wait, but only if nothing else was
    |                   let go of that piece, by her or from her address,
    |                   in this long. Never shorter than the wait.
    | by_address:       whether to count by network address at all. To be
    |                   switched off (SHOP_HOLDS_BY_ADDRESS=false) only
    |                   where the host shows the site one address for every
    |                   visitor (docs/hosting-verification.md): there the
    |                   limits by address would be limits on everyone.
    |
    | "One visitor" is a random name kept in her session
    | (App\Shop\Cart\Cart::visitor()). It lives in a cookie she can throw
    | away, which is why the same limits are also counted by address
    | (App\Shop\Checkout\StartCheckout). Of the address only a keyed HMAC
    | is kept, on the order. How often checkout may be started at all is
    | limited too (`starts`, below). Zero switches a limit off.
    |
    */

    'holds' => [
        'max_unpaid' => max(0, (int) (in_array(env('SHOP_MAX_UNPAID_PER_VISITOR'), [null, ''], true) ? 3 : env('SHOP_MAX_UNPAID_PER_VISITOR'))),
        'max_unpaid_per_address' => max(0, (int) (in_array(env('SHOP_MAX_UNPAID_PER_ADDRESS'), [null, ''], true) ? 6 : env('SHOP_MAX_UNPAID_PER_ADDRESS'))),
        'cooldown_minutes' => max(0, (int) (in_array(env('SHOP_HOLD_COOLDOWN_MINUTES'), [null, ''], true) ? 10 : env('SHOP_HOLD_COOLDOWN_MINUTES'))),
        'exemption_lookback_minutes' => max(0, (int) (in_array(env('SHOP_HOLD_EXEMPTION_LOOKBACK_MINUTES'), [null, ''], true) ? 60 : env('SHOP_HOLD_EXEMPTION_LOOKBACK_MINUTES'))),
        'by_address' => filter_var(env('SHOP_HOLDS_BY_ADDRESS', true), FILTER_VALIDATE_BOOL),
    ],

    /*
    |--------------------------------------------------------------------------
    | The cart, and how often checkout may be started
    |--------------------------------------------------------------------------
    |
    | A visitor's cart is kept in her session (App\Shop\Cart\Cart).
    |
    | cart.max_lines:    how many lines one cart may have.
    | cart.max_quantity: the most of one print size on a line.
    |
    | Pressing "Check out" for a new cart writes an order and may hold an
    | original. Besides the limits on holding (below), how often it may be
    | pressed at all is limited, counted by the hour:
    |
    | starts.per_visitor_per_hour: by one visitor (one session).
    | starts.per_address_per_hour: from one network address, whatever the
    |                    session: a visitor who throws her cookie away is
    |                    still counted here. Higher, since one address can
    |                    be many households.
    |
    | Only a press that would write a new order counts; a press that goes
    | back to an order's payment page does not. An empty value counts as
    | not set.
    |
    */

    'cart' => [
        'max_lines' => 30,
        'max_quantity' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Made to order
    |--------------------------------------------------------------------------
    |
    | made_to_order.max_quantity: the most of one made-to-order piece on a
    |                             line of a cart. Each is made by hand.
    |
    | notes.refused: words and phrases that a buyer's note on a made-to-order
    |                piece may not contain (App\Shop\MadeToOrder\CustomerNotes,
    |                D-174): for requests that are clearly not acceptable.
    |                Matched on whole words, whatever the capitals and
    |                accents, so a word that merely contains one (a place
    |                name, a surname) is not refused. An entry ending in *
    |                matches every word that begins so; an entry of several
    |                words matches them in a row. The list here is short on
    |                purpose. SHOP_NOTES_ALSO_REFUSED adds to it without a
    |                change of code: entries separated by commas.
    |
    | A visitor whose note is refused is told only that it cannot be taken
    | as written. The entry that matched is never shown, logged or kept.
    | Passing the list is not acceptance: Cornelia reads every note.
    |
    */

    'made_to_order' => [
        'max_quantity' => 5,
    ],

    'notes' => [
        'refused' => [
            'fuck*', 'motherfuck*', 'shit', 'bullshit', 'cunt*', 'bitch*', 'asshole*', 'porn*', 'xxx',
            'nazi*', 'hitler', 'swastika*', 'kkk', 'ku klux klan', 'white power', 'heil',
            ...array_values(array_filter(array_map(trim(...), explode(',', (string) env('SHOP_NOTES_ALSO_REFUSED', ''))))),
        ],
    ],

    'starts' => [
        'per_visitor_per_hour' => max(1, (int) (env('SHOP_STARTS_PER_VISITOR_PER_HOUR') ?: 12)),
        'per_address_per_hour' => max(1, (int) (env('SHOP_STARTS_PER_ADDRESS_PER_HOUR') ?: 40)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Emails about orders
    |--------------------------------------------------------------------------
    |
    | mail.per_day: how many emails about orders the site sends in a day
    |               (App\Shop\Orders\OrderEmails): to buyers (confirmed,
    |               sent, refunded, cancelled) and to the studio (a new
    |               order, an order that needs attention). Their own limit:
    |               they are neither counted in nor held back by the limit
    |               on emails that strangers can cause (config/site.php,
    |               D-147). The studio is told of every paid order, and of
    |               an order that needs attention because money is
    |               involved, whatever this number: those are counted and
    |               never held back. Past it, the others are not sent, the
    |               order's history says so, and the log does.
    |
    | An empty value counts as not set.
    |
    */

    'mail' => [
        'per_day' => max(1, (int) (env('SHOP_ORDER_EMAILS_PER_DAY') ?: 40)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Requests and quotes
    |--------------------------------------------------------------------------
    |
    | A visitor asks for a piece from a series that Cornelia agrees first,
    | or for an individual commission; Cornelia answers with a quote and an
    | invitation to pay (plan section 9, App\Shop\Requests).
    |
    | quotes.valid_days:      how long a quote can be paid after it is sent,
    |                         unless she chooses another date for it.
    | quotes.max_valid_days:  the furthest date she can choose.
    | quotes.pay_per_minute:  presses of "Pay for this" on one quote's page
    |                         from one network address in a minute. A press
    |                         that finds the quote's order goes back to it
    |                         and writes nothing new.
    | quotes.sends_per_minute: presses of "Send to the buyer" and "Withdraw
    |                         this quote" by one person in the studio in a
    |                         minute.
    | requests.acknowledgements_per_day: emails to requesters saying their
    |                         request arrived. A stranger causes each, to an
    |                         address of her choosing, so each also counts in
    |                         site.mail.outsider_daily_limit; past either,
    |                         the request is kept and listed all the same,
    |                         and its acknowledgement page still shown.
    |
    | How many requests are taken at all is the Contact form's limit, shared
    | with it (config/site.php, `inquiries`): a request is a message from a
    | stranger like any other (D-147).
    |
    */

    'quotes' => [
        'valid_days' => max(1, (int) (env('SHOP_QUOTE_VALID_DAYS') ?: 14)),
        'max_valid_days' => 90,
        'pay_per_minute' => max(1, (int) (env('SHOP_QUOTE_PAYS_PER_MINUTE') ?: 12)),
        'sends_per_minute' => max(1, (int) (env('SHOP_QUOTE_SENDS_PER_MINUTE') ?: 20)),
    ],

    'requests' => [
        'acknowledgements_per_day' => max(0, (int) (in_array(env('SHOP_REQUEST_ACKNOWLEDGEMENTS_PER_DAY'), [null, ''], true) ? 20 : env('SHOP_REQUEST_ACKNOWLEDGEMENTS_PER_DAY'))),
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
