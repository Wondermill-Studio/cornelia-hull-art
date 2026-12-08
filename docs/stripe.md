# Stripe

**Status: written from documentation, UNVERIFIED against Stripe.** The
Stripe gateway was written from Stripe's public documentation as read on
8 December 2026. No Stripe account, key or API call existed when it was
written, and none was made. Its tests run against a stand-in built by hand
from the documented shapes. Until the test-mode checks in section 7 have
been run and their results written into section 8, nothing on this page is
to be described as verified, working with Stripe, or ready for payments.

No live transaction is authorised (`D-164`). The Stripe account is in the
end to be Cornelia's or her legal business's (`D-170`); its configuration,
the name on statements, who may see its dashboard, and whether and how
sales tax is collected are not decided (`D-168`).

Contents: 1. What is built. 2. Settings. 3. How the site reads Stripe: the
rules and their sources. 4. Where the documentation differed from the
design. 5. What is assumed and unverified. 6. Setting up a test-mode
account. 7. The test-mode checklist. 8. Results. 9. What "verified" means.

## 1. What is built

| Part                        | Where                                                                                                       | What it does                                                                                                 |
| --------------------------- | ----------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| The gateway                 | `app/Payments/Stripe/StripeGateway.php`                                                                     | The shop's five operations (`App\Payments\PaymentGateway`) on Stripe's hosted Checkout                       |
| Calls                       | `StripeClient.php`, `StripeAnswer.php`                                                                      | Laravel's HTTP client: the key, the pinned API version, time limits, no retries, no redirects                |
| The request for a page      | `SessionRequest.php`                                                                                        | The parameters of "Create a Checkout Session", in a fixed order                                              |
| Reading a page              | `SessionFacts.php`                                                                                          | A Checkout Session, its PaymentIntent, charge and refunds, as the shop's facts                               |
| Messages                    | `WebhookSignature.php`, `StripeGateway::readMessage`                                                        | The `Stripe-Signature` check, and which page or payment a message is about                                   |
| Settings and their guard    | `StripeConfig.php`, `config/shop.php`                                                                       | Which keys are accepted where                                                                                |
| Keeping secrets out of text | `Redact.php`                                                                                                | Keys, signing secrets, addresses and email addresses are removed from anything logged or thrown              |
| The operator's check        | `php artisan shop:check-gateway`                                                                            | Reads only. Reports mode, API version, signing secrets set, clock difference, reachability. Prints no secret |
| Tests                       | `tests/Feature/Shop/Stripe*Test.php`, `PaymentGatewayContractTest.php`, `tests/Support/Shop/FakeStripe.php` | Section 9 says what they do and do not show                                                                  |

The site does not use Stripe's PHP library to talk to Stripe. It is in
`composer.json` from an earlier work package and is used in one test only,
as a second opinion on the signature arithmetic. Why: the shop must know
exactly which status means what, must never retry behind its own back,
must send the same bytes for the same request, and must be testable with
Laravel's faked HTTP client, including the check that no call is made with
a database transaction open. Whether to keep the library as a
development-only dependency or remove it is for the owner.

Nothing shown to a buyer or in the studio names Stripe. The reasons the
shop cannot be turned on say "the payment provider".

## 2. Settings

All in Doppler, never in the repository (`docs/secrets.md`). Examples in
this repository are placeholders that are not keys, such as
`sk_test_PLACEHOLDER`.

| Setting                          | Meaning                                                                                                                                          |
| -------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| `STRIPE_SECRET`                  | The secret key, or a restricted key. With none set the site uses the fake gateway (never in production)                                          |
| `STRIPE_MODE`                    | `test` or `live`. Outside production: `test`, and may be left empty. In production it has no default: `test` on staging, `live` on the live site |
| `STRIPE_WEBHOOK_SECRET`          | The signing secret of the endpoint (`whsec_…`). Required                                                                                         |
| `STRIPE_WEBHOOK_SECRET_PREVIOUS` | The secret before it, only while one is being rolled                                                                                             |
| `STRIPE_TAX_CODE`                | Stripe's tax code for what is sold. Only used with `SHOP_TAX_STRATEGY=gateway`                                                                   |
| `SHOP_TAX_STRATEGY`              | `none` (default) or `gateway` (Stripe Tax works it out). Not decided (`D-168`)                                                                   |
| `SHOP_CHECKOUT_PAGE_MINUTES`     | How long a payment page stays open: 35 by default, held between 32 and 1430 ("The clock", section 3)                                             |
| `SHOP_GATEWAY`                   | Normally empty. `fake` forces the fake gateway outside production                                                                                |

The guard (`StripeConfig::from`), each case tested in
`StripeSetUpTest.php`:

- Outside production (local, testing, browser tests) only test keys
  (`sk_test_`, `rk_test_`) are accepted. A live key there is refused,
  whatever `STRIPE_MODE` says.
- In production `STRIPE_MODE` must be stated. Staging runs as production
  (`docs/staging-plan.md`), so the site cannot tell staging from live by
  its environment; a stated mode is what stops a live key on staging and a
  test key on the live site. The key must be of the stated mode.
- The signing secret is required. Without it the gateway cannot be had,
  the shop cannot be turned on, and `/payments/stripe/messages` answers
  "not found".
- The fake gateway never exists in production, with or without keys.
- Answers and messages from Stripe carry `livemode`. One from the other
  mode than the site states is not believed.

The API version is not a setting: `StripeClient::API_VERSION`,
`2026-11-18.endive`, sent as `Stripe-Version` with every call
([versioning](https://docs.stripe.com/api/versioning),
[upgrades](https://docs.stripe.com/upgrades)).

## 3. How the site reads Stripe: the rules and their sources

Every page was read on 8 December 2026 for API version
`2026-11-18.endive`. The same rules are in the comments of the classes
named. "Safe side" means: the choice that keeps a piece held and tells a
person, never the one that could sell it twice or lose a payment.

### Asking for a payment page

`POST /v1/checkout/sessions` with an `Idempotency-Key`.

| Stripe answers                                                                 | The site takes it as                                    | Source                                                                                                                                                              |
| ------------------------------------------------------------------------------ | ------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 200, a session whose `client_reference_id` is this order's, in the site's mode | The page                                                | [Create a Session](https://docs.stripe.com/api/checkout/sessions/create)                                                                                            |
| 200, anything else, or a body that cannot be read                              | Unknown                                                 | Safe side                                                                                                                                                           |
| No answer, a timeout, a connection error                                       | Unknown                                                 | [Low-level errors](https://docs.stripe.com/error-low-level)                                                                                                         |
| 5xx                                                                            | Unknown                                                 | "Treat the outcome of a request that returns 500 as indeterminate" ([low-level errors](https://docs.stripe.com/error-low-level))                                    |
| 409                                                                            | Unknown                                                 | Another request with the same key is still running ([errors](https://docs.stripe.com/api/errors), [idempotency](https://docs.stripe.com/api/idempotent_requests))   |
| 429                                                                            | Unknown                                                 | [Rate limits](https://docs.stripe.com/rate-limits)                                                                                                                  |
| 401, 403                                                                       | Unknown, and an error in the log                        | The site's key is wrong. It says nothing about an earlier call                                                                                                      |
| 400 with `idempotency_error`                                                   | Unknown                                                 | The key was used with other parameters; a page may exist under it ([idempotency](https://docs.stripe.com/api/idempotent_requests))                                  |
| Any other 4xx                                                                  | A refusal **only after** the list shows no page (below) | Validation failures are not stored with the key ([idempotency](https://docs.stripe.com/api/idempotent_requests)); the order of checks on a repeat is not documented |

**A refusal is never trusted alone.** Stripe takes `expires_at` only
"from 30 minutes to 24 hours after Checkout Session creation". A request
repeated a few minutes after the first is, taken by itself, too late.
Stripe's documentation says a repeat with the same key returns the stored
answer, and does not say whether the repeat's parameters are checked
first. So before a refusal stands, the site lists the sessions created in
the only stretch this checkout's could have been created in and looks for
one whose `client_reference_id` is the order's number and whose
`metadata[checkout]` is the fingerprint of this checkout's idempotency
key ([List Sessions](https://docs.stripe.com/api/checkout/sessions/list);
it cannot be filtered by reference, so the site reads through it, up to
500 sessions: `shop.stripe.lookup_pages`, a hundred to a page). Found:
that is the page. Not found, with the list read to its end: refused. List
unreadable or longer than the site reads: unknown.

**The stretch that is listed, and its limit.** `created` from one hour
before the checkout was first written (kept with the stored request as
`made_at`) to the closing time less 30 minutes plus ten minutes' slack.
With the default page of 35 minutes that is about an hour and a quarter
of sessions, whatever the day's total, so 500 is not reached by a shop of
this size: it would take more than six new payment pages a minute for
over an hour. If it ever were reached the answer is "unknown", the hold
is kept, and the order comes to the studio's attention after
`SHOP_ATTENTION_AFTER_MINUTES`; nothing is released. The hour before is
for a clock that is out: `created` is by Stripe's clock and `made_at` by
the site's. A stored request from before `made_at` was kept is looked for
through the whole 24 hours before its closing time, as earlier.

**The same bytes on every repeat.** A repeat under the same idempotency
key must be the same request, or Stripe answers 400 `idempotency_error`.
Everything the request is built from is therefore stored with the
checkout when it is first written (`checkouts.request`): the lines,
shipping, currency, country, closing time, the two return addresses, the
tax strategy, the buyer's email where one is known beforehand (a quote),
and the gateway's own settings of that moment, which are the ways of
paying (`payment_methods`) and the tax code (`STRIPE_TAX_CODE`). A change
to any setting, or to the order's email, between the first send and a
repeat does not change what is sent. Two things are still read at the
moment of sending and are not part of the body: the secret key and the
API version (a header). Changing the API version in code between a first
send and its repeat is the one way left to send a different request under
one key. What Stripe answers then is not documented; an
`idempotency_error` is taken as "unknown" and settled through the list. The stored email is removed again
when a buyer's details are removed from the order.

**The clock.** `expires_at` is the site's time plus
`SHOP_CHECKOUT_PAGE_MINUTES` (35 by default, never less than 32), and
Stripe judges it by its own clock: at least 30 minutes ahead. So with the
default the site's clock may be up to about four and a half minutes slow
before Stripe refuses new pages for closing too soon (with the least, 32:
about a minute and a half). A clock that is fast does no harm here; it
only makes pages live that much longer. Messages are the other place the
clock matters: one whose signed time differs from the site's clock by
more than 300 seconds is refused (400), in either direction, and Stripe
then retries it. `shop:check-gateway` measures the difference against the
`Date` of Stripe's answer: more than 10 seconds is a warning, more than 60
is a fault. The server should keep its clock set by itself (NTP); on
shared hosting that is the host's doing, and the command is how to see
whether it does.

**After the page's closing time nothing is posted.** Stripe keeps a key
"at least 24 hours" and then "generate[s] a new request if a key is
reused" ([idempotency](https://docs.stripe.com/api/idempotent_requests)).
A page can no longer be made by then anyway. Only the list is asked: a
page found is recorded and settled like any other; none found is "never
made", and the hold is released on that.

What is sent is the table at the top of `SessionRequest.php`. In short:
`mode=payment`; the order's own lines as `price_data` (nothing is kept in
Stripe's catalogue); one fixed shipping rate; the one country; the order's
number as `client_reference_id` and in `metadata` on the session and its
PaymentIntent; `expires_at`; `allowed_payment_method_types` of `card`;
`adaptive_pricing[enabled]=false`; `automatic_tax[enabled]` true only when
the tax strategy is `gateway`, and then every price and the shipping are
`tax_behavior=exclusive`. The older `payment_method_types` parameter no
longer exists in this API version.

### Reading a page

`GET /v1/checkout/sessions/{id}?expand[]=payment_intent.latest_charge`,
then `GET /v1/refunds?payment_intent=…` when there is a charge.

| The shop's fact   | Stripe's field                                                                                                      | Source                                                                                                                             |
| ----------------- | ------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| Status            | `status`: `open`, `complete`, `expired`                                                                             | [Session object](https://docs.stripe.com/api/checkout/sessions/object)                                                             |
| Paid              | `payment_status` is `paid`, or the PaymentIntent's `status` is `succeeded`                                          | [Session object](https://docs.stripe.com/api/checkout/sessions/object), [fulfilment](https://docs.stripe.com/checkout/fulfillment) |
| Amount before tax | `amount_subtotal`                                                                                                   | Session object                                                                                                                     |
| Shipping          | `shipping_cost.amount_subtotal`                                                                                     | Session object                                                                                                                     |
| Tax               | `total_details.amount_tax`                                                                                          | [Tax with Checkout](https://docs.stripe.com/tax/checkout/page)                                                                     |
| Total             | `amount_total`                                                                                                      | Session object                                                                                                                     |
| Currency          | `currency`                                                                                                          | Session object                                                                                                                     |
| The order         | `client_reference_id`; `metadata.order` must not contradict it                                                      | Session object                                                                                                                     |
| The payment       | `payment_intent` (its id)                                                                                           | Session object                                                                                                                     |
| Disputed          | The PaymentIntent's `latest_charge.disputed`                                                                        | [Charge object](https://docs.stripe.com/api/charges/object)                                                                        |
| Refunds           | Every refund of the PaymentIntent: `id`, `amount`, `status`                                                         | [Refund object](https://docs.stripe.com/api/refunds/object), [list](https://docs.stripe.com/api/refunds/list)                      |
| Buyer and address | `customer_details.email`, `.name`; `collected_information.shipping_details` (in this version; not at the top level) | Session object                                                                                                                     |

| Case                                                                       | The site takes it as                                                                            |
| -------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------- |
| An amount missing, null, negative or not a whole number                    | Not stated. Never zero. A paid page that does not state all four amounts is brought to a person |
| No currency, an unknown status, another object, another id, the other mode | No answer at all ("unreachable"): asked again later                                             |
| 404 with Stripe's `resource_missing`                                       | "No such page": brought to a person (`PageNotFound`), never taken as closed                     |
| A 404 that is not Stripe's own error body, any other status, no answer     | Unreachable                                                                                     |
| A succeeded PaymentIntent whose `amount` is not the page's `amount_total`  | Total not stated, so it does not add up                                                         |
| A succeeded PaymentIntent whose `currency` is not the page's               | Currency stated as `XXX` (ISO 4217's "no currency"), so it does not match                       |
| A refund list that cannot be read to its end                               | Unreachable. Half the refunds are not the refunds                                               |
| Refund `pending`, `requires_action`, or a status the site does not know    | On its way: counts for nothing                                                                  |
| Refund `succeeded` / `failed` / `canceled`                                 | Went through / did not / cancelled ([refunds](https://docs.stripe.com/refunds))                 |
| `complete` and not paid                                                    | Stated as it is: the hold is kept and a person is told. See section 4                           |
| `expired` while the PaymentIntent is `processing` or `requires_capture`    | Stated as complete and not paid: nothing is released                                            |
| `expired` while the PaymentIntent has `succeeded`                          | Paid on a page that closed: brought to a person                                                 |

### Closing a page

`POST /v1/checkout/sessions/{id}/expire`
([Expire a Session](https://docs.stripe.com/api/checkout/sessions/expire)).

| Stripe answers                                                    | The site takes it as                                                                             |
| ----------------------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| 200, the session `expired`, not paid, no payment under way        | Closed                                                                                           |
| 200 or a later read showing it paid                               | Already paid                                                                                     |
| 404 with `resource_missing`                                       | Not found                                                                                        |
| Any other 4xx ("already expired or isn't in an expireable state") | The session is read: `expired` and unpaid is Closed; paid is Already paid; anything else Unknown |
| No answer, 5xx, 409, 429, 401, 403, an unreadable body            | Unknown: the hold is kept                                                                        |

### Messages

Address: `POST /payments/stripe/messages`. Header: `Stripe-Signature`.
Source: [webhooks](https://docs.stripe.com/webhooks), "Verify webhook
signatures manually".

- The header's `t` and every `v1` are read; `v0` and unknown entries are
  ignored, in any order. The signed text is `t`, a full stop, and the body
  exactly as it arrived. HMAC-SHA256 with the signing secret, compared in
  constant time. Either of two secrets may match (current and previous).
- Tolerance: 300 seconds either way, never zero.
- The body must be a "snapshot" Event (`object: "event"`). The "thin"
  format is refused, which shows in Stripe's dashboard as failed
  deliveries.
- `livemode` must be the site's mode.
- A message's contents are never applied. It only says which page or
  payment to ask about; the site then reads the facts afresh, the same
  code path reconciliation uses.

| Event types ([list](https://docs.stripe.com/api/events/types))                                                    | Taken as                           |
| ----------------------------------------------------------------------------------------------------------------- | ---------------------------------- |
| `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed` | Look at this page again            |
| `checkout.session.expired`                                                                                        | Look at this page again            |
| `refund.created`, `refund.updated`, `refund.failed`, `charge.refunded`, `charge.refund.updated`                   | Look at this payment's page again  |
| `charge.dispute.*`                                                                                                | Look at this payment's page again  |
| Anything else, or one of the above that names no page or payment                                                  | Stored, answered 200, nothing done |

**`charge.refund.updated`.** The site takes it like the other refund
messages if it arrives, but the endpoint in section 6 does not subscribe
to it, on Stripe's own advice: it "occurs whenever a refund is updated on
selected payment methods. For updates on all refunds, listen to
`refund.updated` instead"
([types of events](https://docs.stripe.com/api/events/types), read 8
December 2026). `refund.created`, `refund.updated` and `refund.failed`
are subscribed to. That `refund.updated` does tell the site of every
change is on the list to check (section 5). Missing one loses nothing for
long: every paid checkout, and every checkout that closed with a payment
noted, is asked about again daily for 120 days.

**How long the site may take, and the same message twice.** Stripe waits
a limited time for the answer to a delivery, which its documentation does
not state in seconds, and tries again later if none comes: "Your endpoint
must quickly return a successful status code (`2xx`) before any complex
logic that could cause a timeout"; "Stripe attempts to deliver events to
your destination for up to three days with an exponential back off in
live mode", and in a sandbox "three times over the course of a few hours"
([webhooks](https://docs.stripe.com/webhooks), read 8 December 2026). The
site does its work before it answers: it verifies the signature, stores
the message, asks Stripe for the facts (one call for the session, and
one more for its refunds when it has a charge; each limited by
`shop.gateway_timeouts`, 3 seconds to connect and 10 in all) and
applies them. So an answer normally takes well under a second and at the
worst, with Stripe slow, some tens of seconds, which may be past what
Stripe waits. That is allowed for rather than avoided:

- If Stripe cannot be asked, the site answers 503 and the stored message
  is applied by the next run of `shop:reconcile`, or by Stripe's retry,
  whichever comes first.
- If the site did the work and Stripe had stopped waiting, Stripe sends
  the same message again. **Duplicate deliveries are expected**, also
  without any timeout ("Webhook endpoints might occasionally receive the
  same event more than once"). A retry carries a new signature and time
  ("we generate a new signature and timestamp for the new delivery
  attempt"), so it is not refused as too old. A message is kept once by
  its event id
  and applying the facts a second time changes nothing, so a repeat is
  answered 200 and does nothing.
- Messages may arrive in any order ("Stripe doesn’t guarantee the
  delivery of events in the order that they’re generated"). None is
  applied from its own contents; each only makes the site read the facts as they are now.

What to look at on the host is the time the delivery took, in the
dashboard's record of each delivery (checklist item 5).

## 4. Where the documentation differed from the design

The plan (`docs/plans/phase-5-shop.md`, sections 5 to 7) made assumptions
that work package 8 was to confirm. What was found, and what was done.
Each is a choice made while building, to be recorded in the decision
register by the owner or on his say; none is his decision yet.

1. **How long a page may stay open.** Confirmed: 30 minutes at least, 24
   hours at most. `SHOP_CHECKOUT_PAGE_MINUTES` is held between 32 and 1430,
   and is 35 unless set (after the review of Phase 5: 31 left about a
   minute for a slow clock and a slow request).
2. **A repeat is "late" almost at once.** Any repeat more than a minute
   after the first asks for a closing time under 30 minutes away. Whether
   Stripe answers such a repeat with the stored page or with a refusal is
   not documented. The site is built to be right either way (section 3),
   and both ways are tested.
3. **How long a key is remembered.** "At least 24 hours", then a reused
   key makes a new request. The design had assumed a repeat was always
   safe. Done: nothing is posted once the page's closing time has passed.
4. **A 500 is stored with the key.** Stripe stores the result "after
   endpoint execution begins", including a 500, and gives it again for
   the same key. A checkout that got a 500 therefore stays "starting"
   until its closing time, and is then settled from the list. The hold is
   kept for that half hour: the safe side.
5. **"Expired" is final**, by the documentation ("No further processing
   will occur"; only an `open` session can be expired, and `open` means
   "payment processing has not started"). What happens to a payment
   being confirmed in the same moment as the expiry call is not
   documented. The site does not rely on the word alone: it also reads
   the PaymentIntent, and an expired page with a payment under way or
   succeeded is never taken as closed.
6. **Complete and not paid.** Documented only for ways of paying that
   settle later, which the site does not offer (`card` only). If it
   occurs all the same: the hold is kept and a person is told. It is
   taken as ended, unpaid, only when the PaymentIntent is `canceled` or
   back at `requires_payment_method` with a recorded failure, and the
   page's own closing time has passed. This rule is the site's reading
   and is unverified.
7. **A refund can be cancelled after it showed as succeeded** (in the
   dashboard, for a short time). The shop allowed "succeeded" to become
   "failed" only; it now also allows "cancelled". The order then needs a
   person, as before.
8. **Checkout waits for the site's answer to `checkout.session.completed`**
   before sending the buyer back, up to 10 seconds
   ([fulfilment](https://docs.stripe.com/checkout/fulfillment)). The
   site's handler asks Stripe for the facts before it answers, with a
   10-second limit of its own. If that is slow the buyer waits, and is
   then sent back regardless; her order page says the payment is being
   confirmed until it is. Unchanged; to be watched in test mode.
9. **Two formats of event.** A destination sends "snapshot" or "thin"
   events. The site needs snapshot.
10. **Adaptive Pricing** defaults to the account's setting and could show
    a buyer another currency. The site turns it off on every page.
11. **`payment_method_types` is gone** from the create call in this
    version; `allowed_payment_method_types` narrows what the account's
    settings would offer.
12. **The shipping address moved** to
    `collected_information.shipping_details`.
13. **The plan said Stripe's library would be used.** It is not
    (section 1).

## 5. What is assumed and unverified

Everything. In particular, things the documentation does not settle and
the site has taken the safe side on.

**Check first in test mode**, before anything else, because a wrong name
here means no payment page can be made at all (Stripe answers 400 for a
parameter it does not know, and the shop then says it cannot take the
order; nothing is lost and nothing works):

- `ui_mode=hosted_page`. Written from the current reference for creating
  a Session. An independent review doubted the value from memory (older
  versions call the same thing `hosted`). Look at the first request in
  Stripe's log: if it is refused for `ui_mode`, that is the fix, in
  `SessionRequest::pairs()`.
- `allowed_payment_method_types[]`. The same: written from the current
  reference, doubted by the review (older versions have
  `payment_method_types`, which this version no longer takes according
  to the reference). Look at the same first request.
- That `amount_received` on the PaymentIntent is what the payment took
  (the site uses it only to judge whether a payment that did not match
  its order has been given back in full).
- That `refund.updated` arrives for every change of a refund the site
  cares about (pending to succeeded, succeeded to failed or cancelled).

The rest:

- Whether a repeated request is checked before the stored answer is given.
- What `expire` answers for a session already expired (status and code).
  The site does not depend on it: it reads the session after any refusal.
- Whether an open session states `shipping_cost` before the buyer has
  gone through the page. The site takes "absent" as "not stated".
- Whether the list of sessions carries `url`, `metadata` and
  `client_reference_id` for each (the object's documentation says so).
- Whether a session made a moment ago is already in the list. If it is
  not, a repeat that Stripe refuses within seconds of the first could be
  taken as "no page" while one exists. That page's address was never
  given to anyone, so it cannot be paid; it expires by itself.
- Whether `payment_intent` exists on an open session (it is read if there).
- That wallets offered with `card` settle at once like cards.
- How quickly `checkout.session.completed` arrives, and whether the
  site's answer is quick enough on the host.
- The exact shape of every answer. The stand-in used in tests was built
  by hand from the reference pages; it is a reading of them, not a
  recording.
- Stripe Tax end to end: registrations, the tax code, that
  `amount_subtotal` and `shipping_cost.amount_subtotal` stay the
  before-tax amounts with `tax_behavior=exclusive`. If they do not, every
  paid order would be brought to a person as not adding up: nothing
  would be lost, and nothing would work.

## 6. Setting up a test-mode account

Needs the owner's approval, and for the account itself, Cornelia or her
business, whose account it is to be (`D-168`, `D-170`). Nothing here has
been done.

1. **Keys.** In the account's sandbox (test mode), a restricted key is
   preferable to the secret key. Permissions the site uses: Checkout
   Sessions, write; PaymentIntents, read; Charges, read; Refunds, read.
   Balance, read, is optional (it lets `shop:check-gateway` confirm the
   mode). Put it in Doppler as `STRIPE_SECRET`; set `STRIPE_MODE=test`.
2. **The endpoint.** In Workbench, a webhook destination:
    - Address: `https://<the site>/payments/stripe/messages`.
    - Payload style: **Snapshot**.
    - API version: **`2026-11-18.endive`**, the version the site sends.
    - Events, exactly: `checkout.session.completed`,
      `checkout.session.expired`,
      `checkout.session.async_payment_succeeded`,
      `checkout.session.async_payment_failed`, `refund.created`,
      `refund.updated`, `refund.failed`, `charge.refunded`,
      `charge.dispute.created`, `charge.dispute.updated`,
      `charge.dispute.closed`, `charge.dispute.funds_withdrawn`,
      `charge.dispute.funds_reinstated`.
    - Its signing secret goes in Doppler as `STRIPE_WEBHOOK_SECRET`.
3. **Dashboard settings to look at and write down:** payment methods
   (cards; Apple Pay and Google Pay if wanted; nothing that settles
   later); whether Stripe emails receipts (the site also sends its own
   email); the public business name, branding and statement descriptor
   shown on the payment page (the account owner's); Stripe Tax off unless
   `SHOP_TAX_STRATEGY=gateway` has been decided, and then its
   registrations and default tax code.
4. **Reaching a local site.** Stripe cannot post to
   `corneliahull.localhost`. Two ways, both needing approval:
    - **On staging**, with a real test-mode endpoint. The host's password
      protection must let `POST /payments/stripe/messages` through without
      a password, with its body and `Stripe-Signature` header untouched
      (`docs/hosting-verification.md`, D12). This is the check that counts.
    - **Locally, with the Stripe CLI** (`stripe listen --forward-to
      http://corneliahull.localhost:8000/payments/stripe/messages`, which
      prints a signing secret of its own). This is a host-level install,
      or a container image, and a login to the account: an option for the
      owner to approve, not installed.
5. `php artisan shop:check-gateway` should then end with "Nothing wrong
   was found".

## 7. The test-mode checklist

Test cards ([testing](https://docs.stripe.com/testing)): `4242 4242 4242
4242` pays; `4000 0000 0000 0002` is declined; `4000 0000 0000 9995`
insufficient funds; `4000 0027 6000 3184` asks for 3-D Secure;
`4000 0000 0000 0259` pays and is then disputed; `4000 0000 0000 5126`
pays, and a refund of it succeeds and then fails; `4000 0000 0000 7726`
pays, and a refund of it is pending and then succeeds. Any future expiry,
any CVC. Made-up names and addresses only.

For each: do it, look at the order in the studio and at the event's
delivery in Stripe's dashboard, and write the result in section 8.

**A. Set-up**

1. `shop:check-gateway` passes; the mode is `test`; the clock difference
   is a few seconds at most; the version answered is the one sent.
2. With `STRIPE_WEBHOOK_SECRET` removed, the shop cannot be turned on and
   the studio says why without naming Stripe.
3. A live key on staging is refused (try with a made-up `sk_live_` value;
   never a real one).

**B. The plain path**

4. Buy an original. The page shows the right title, price, shipping, the
   country limited to the United States, cards only, the order's number
   nowhere it should not be. The request in Stripe's log shows the
   parameters of `SessionRequest.php` and API version
   `2026-11-18.endive`.
5. Pay with 4242. The order is Paid within seconds; amounts, the buyer's
   name, email and address are right; the piece is Sold; the emails go.
   The delivery of `checkout.session.completed` shows 200, and how long
   the site took to answer (item 8 of section 4).
6. 3-D Secure card: the same, after the extra step.
7. Declined card: the page stays open; the order stays "waiting"; a
   second try with 4242 pays it.
8. Apple Pay or Google Pay, if turned on: as 5.

**C. Each integrity case of the plan's section 7 that touches Stripe**

| Case                                                   | How to provoke it in test mode                                                                                                                                                                                                                                                                                 | Expected                                                                                                                                                                                                                                                                  |
| ------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The gateway times out while a page is being made       | Block `api.stripe.com` for a moment (or lower `shop.gateway_timeouts` in `config/shop.php` on a test site) and press Pay                                                                                                                                                                                       | "Starting"; the piece held; the next run of `shop:reconcile` finds or makes the one page                                                                                                                                                                                  |
| The application stops after the page is made           | Stop the app container between the request appearing in Stripe's log and the redirect; start it again                                                                                                                                                                                                          | One session in Stripe; the checkout recovers it; no second session                                                                                                                                                                                                        |
| **A repeat of the same request**                       | From the log of the case above: note whether the second `POST` was answered 200 with `Idempotent-Replayed: true`, or 400 about `expires_at`                                                                                                                                                                    | Either; write down which. This settles item 2 of section 4                                                                                                                                                                                                                |
| The same message twice                                 | "Resend" on the event in the dashboard                                                                                                                                                                                                                                                                         | 200 both times; nothing changes the second time                                                                                                                                                                                                                           |
| Messages out of order                                  | Pay; then resend an older `checkout.session.expired` of another order's page, and resend `completed` after a refund                                                                                                                                                                                            | The order's state follows what Stripe states now, never the message                                                                                                                                                                                                       |
| A message arrives while the site is down               | Stop the app; pay on an open page; start the app                                                                                                                                                                                                                                                               | Stripe retries, or `shop:reconcile` finds it; Paid either way                                                                                                                                                                                                             |
| Amount, currency, status or order does not match       | Cannot be provoked honestly through Checkout. Create a session by hand in the dashboard's API shell with another amount and this order's number, and pay it                                                                                                                                                    | Needs attention; not Paid; the piece still held                                                                                                                                                                                                                           |
| The page expires unpaid                                | Open a page and wait 36 minutes; also: cancel the order from the order page                                                                                                                                                                                                                                    | `checkout.session.expired` arrives; the piece is Available again. Cancelling expires the session                                                                                                                                                                          |
| **Pay in the last moment**                             | Open the page, wait until a minute before its time, pay; and separately, cancel the order in one tab while paying in another                                                                                                                                                                                   | Paid, or not completed, never both. Write down what `expire` answers when it loses (section 5)                                                                                                                                                                            |
| The gateway cannot be reached when the time has passed | Block `api.stripe.com` past the closing time                                                                                                                                                                                                                                                                   | The hold is kept; attention after the set time; settled when Stripe answers                                                                                                                                                                                               |
| A full and a partial refund                            | Refund in the dashboard: part, then the rest. Then with card `…5126` (succeeds, then fails) and `…7726` (pending, then succeeds). Cancel a refund within 30 minutes                                                                                                                                            | Partly refunded, Refunded; a refund taken back brings the order to attention; the original stays Sold                                                                                                                                                                     |
| **Page and payment disagree about the amount**         | Cannot be provoked through Checkout. In a sandbox: create a session by hand for this order's number, pay it, then compare the session's `amount_total` with its PaymentIntent's `amount_received`; if they can be made to differ (an amount changed on the PaymentIntent through the API before paying), do so | Needs attention, "the amount paid is not the amount of the order"; not Paid; the piece still held. After the whole of `amount_received` is refunded and "Check this payment again" is pressed: the order closes, the piece is Available, and the history shows the refund |
| **A refund fails after the order closed on it**        | The case above with card `…5126` (its refund succeeds, then fails): refund in full, let the order close, wait for the refund to fail                                                                                                                                                                           | `refund.failed` (or the daily check) brings the order to attention, "a refund did not go through after the order was closed"; the order stays Not completed; nothing is held again                                                                                        |
| A dispute                                              | Pay with `…0259`                                                                                                                                                                                                                                                                                               | The order needs attention: disputed                                                                                                                                                                                                                                       |
| A forged message                                       | `curl` the address with a made-up body, with no signature, a wrong one, and a true one replayed after ten minutes                                                                                                                                                                                              | 400 each time; nothing stored                                                                                                                                                                                                                                             |
| A quote paid twice, or after withdrawal                | As the fake gateway's tests, with real pages: withdraw a quote while its page is open                                                                                                                                                                                                                          | The session is expired at Stripe before the quote is withdrawn                                                                                                                                                                                                            |
| Rolling the signing secret                             | Roll it in the dashboard with a delay; put the old one in `STRIPE_WEBHOOK_SECRET_PREVIOUS` and the new one in `STRIPE_WEBHOOK_SECRET`                                                                                                                                                                          | No delivery fails during the roll                                                                                                                                                                                                                                         |

**D. Secrets**

9. After all of the above, search the application's log and the failed
   jobs for `sk_`, `rk_`, `whsec_`, `checkout.stripe.com` and a test
   buyer's email address. None may be found.

**E. Tax, only if `SHOP_TAX_STRATEGY=gateway` is being considered**

10. With Stripe Tax on in test mode and a registration in one state: buy
    to an address there and to one elsewhere. Tax appears on the page for
    the first only; the order records it; the total is the sum.

## 8. Results

None yet. When the checks are run, record for each: the date, who ran it,
on which site, the session or event identifier (identifiers are not
secrets; keys and signing secrets never go here), what was expected and
what happened.

| Check | Date | Site | Result |
| ----- | ---- | ---- | ------ |
|       |      |      |        |

## 9. What "verified" means

- **Tested here (now):** the site's code does what section 3 says when it
  is given answers of the documented shapes. `StripeGatewayTest`,
  `StripeMessagesTest`, `StripeInTheShopTest`, `StripeSetUpTest`, and
  `PaymentGatewayContractTest` (the same promises asked of the fake
  gateway and of Stripe's). No test calls Stripe.
- **Verified in test mode (not yet):** every item of section 7 was run
  against a real Stripe sandbox, on staging, and its result is in
  section 8; anything that differed from section 3 was fixed and run
  again.
- **Live (not authorised):** needs the owner's decisions on the account
  and on tax (`D-168`), and his word that live payments may be taken
  (`D-164`). Then: live keys in the production configuration only,
  `STRIPE_MODE=live`, a live endpoint with the same events and version,
  and one real purchase refunded.

When Stripe's API version is changed, this page is read again against the
new version's documentation and section 7 is run again.
