# Phase 5 plan: shop and made to order

**Status: approved as amended by the owner on 7 December 2026, for local
implementation with the fake gateway (`D-164`).** Proposed the same day;
the owner answered its fourteen questions and asked for the payment
design to be strengthened before anything is built (`D-165`), which
sections 5 to 8 now do. No live transaction is authorised. Nothing is
merged or deployed, and no payment account is created or configured by
the steward.

What the phase must deliver is set by the
[brief](../project-brief.md#shop): a cart, Stripe Checkout, the webhook,
orders in the studio, confirmation emails, made-to-order themes and their
builder, flat shipping, and holds on originals.

## 1. Goal

A visitor can buy an original or a print, or order a made-to-order piece,
without an account, and pay through Stripe. Cornelia sees each order in
the studio and marks it sent. No piece can be sold twice, and no order is
marked paid on anything but the payment provider's signed word.

## 2. Scope

| In                                                                           | Out (later, or never here)                            |
| ---------------------------------------------------------------------------- | ----------------------------------------------------- |
| Prices and "Add to cart" on the artwork page                                 | Customer accounts, order history for buyers           |
| Cart, kept in the visitor's session                                          | Auctions, PayPal, a second gateway                    |
| Checkout through Stripe's hosted page; a fake gateway for tests              | Calculated or international shipping; collection      |
| Holds on originals; stock for prints                                         | Discount codes, gift cards, free-shipping thresholds  |
| The signed webhook, and reconciliation through the same code                 | A refund button in the studio                         |
| Orders in the studio: list, detail, notes, mark sent, cancel                 | Printing or fulfilment services                       |
| Emails to the buyer and to the studio                                        | Pictures uploaded by visitors                         |
| Made-to-order themes; requests, quotes and invitations to pay; direct orders | Invoicing, a customer database, message threads       |
| Site settings: shipping rate, shop on or off; places for the policy pages    | Payment methods that settle days later                |
| Room for a tax amount worked out by the gateway                              | Live Stripe keys and the production webhook (Phase 6) |

The visual design of the new pages follows the existing parts, tokens
and motion presets (`D-163`). Refinement belongs to the design refinement
milestone that follows this phase (`D-158`).

## 3. What is decided, and what is not

### Decided by the owner (`D-164`)

| #   | Matter             | Decision                                                                                                                                       |
| --- | ------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Made to order      | Both ways, chosen per theme: a request that Cornelia approves and prices before an invitation to pay, or a direct purchase                     |
| 2   | Visitors' pictures | No uploads in this phase; reference pictures are exchanged by email                                                                            |
| 5   | Shipping           | One flat rate per order, set in site settings; United States only. No international shipping, collection or free-shipping threshold for now    |
| 6   | Prints             | Optional stock per print size is kept and counted                                                                                              |
| 7   | Holds              | An original is held when checkout starts, not when it is put in a cart                                                                         |
| 8   | Refunds            | Made in Stripe's dashboard; the site records the result. No refund button in the studio                                                        |
| 9   | Ways to pay        | Cards and the wallets that answer at once. Methods that settle later are deferred                                                              |
| 10  | Who sees orders    | Owners and administrators only                                                                                                                 |
| 11  | Emails             | The proposed order and commission emails                                                                                                       |
| 12  | Policy pages       | The site supports them; their text needs the owner's approval before launch                                                                    |
| 13  | Payment interface  | Our own small interface with a Stripe implementation and a fake gateway (`D-004`, now confirmed)                                               |
| 14  | Stripe on staging  | Test-mode credentials only, and any outside configuration only with the owner's approval                                                       |
| —   | Stripe adapter     | May be written against Stripe's current official documentation. It is **not verified** until the test-mode checks of section 14 have been done |
| —   | Host               | The database's transaction and locking behaviour is to be checked on the real host before live commerce is enabled                             |

### Not decided: business matters that remain the owner's (`D-168`)

Nothing below is assumed. Each has a place in the design that works
whichever way it is settled.

| Matter                                                                    | What the build does meanwhile                                                                                                                                              |
| ------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Whose Stripe account it is, the name on statements, who has its dashboard | No account is created or assumed. Everything runs on the fake gateway. Keys, when they exist, go into Doppler by the owner's hand                                          |
| Sales tax: what is owed, and how it is worked out                         | Every order has a tax amount, and the gateway may be the one to work it out (section 6). Zero tax on the fake gateway is a test setting, **not** a decision to charge none |
| Who prints and posts a print, and how long it takes                       | Nothing is promised on the site; a lead time can be written per print size or theme when it is known                                                                       |
| How long buyers' details are kept                                         | Nothing removes them. Orders are built so that an address can later be removed without breaking the order's record                                                         |
| The text of the shipping, returns and privacy pages                       | The pages are ordinary studio pages; checkout links to them when they are on the site. The shop cannot be turned on in production without them (a launch check, Phase 6)   |

## 4. How buying works

1. **Artwork page.** With the shop on, an available original shows its
   price and "Add to cart"; each print size shows its price. A piece that
   is on hold says so and cannot be added.
2. **Cart.** Kept in the visitor's session on the server; no account, no
   cart table. It holds references and quantities, never prices. An
   original can be in it once. Putting a piece in a cart holds nothing.
3. **Checkout starts.** Everything is read again from the database, the
   pieces are reserved and an order is written (section 5). If anything
   changed since the cart was filled, nothing is reserved and the visitor
   is shown what changed.
4. **Stripe's page.** The visitor pays there. No card detail touches
   this site.
5. **Paid.** Only Stripe's signed word marks the order paid (section 6).
   The original becomes Sold and the emails are queued.
6. **Back on the site.** The visitor returns to a page for her order at
   an address that cannot be guessed. If Stripe's word has not arrived,
   the page says the payment is being confirmed and looks again. It never
   claims "paid" on its own.
7. **Not paid.** The reservation is given up only once the payment page
   is known to be closed (section 5, "Closing").

## 5. The checkout lifecycle

The design rule: **no database transaction is open while the gateway is
being called, and every step can fail and be taken again safely.**

### Records

| Record           | Purpose                                                                                                                                                                                                        |
| ---------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `orders`         | What was ordered and by whom, with its own copy of every description and price. Carries the **submission key** of the form that made it (unique), so a form sent twice makes one order                         |
| `order_items`    | The lines: kind, the listing they came from, title, description, chosen options, quantity, unit price                                                                                                          |
| `reservations`   | What an order holds: an original, or a number of one print size. States: held, taken (paid), released. The database allows one held or taken reservation per original, whatever the code does                  |
| `checkouts`      | One attempt to pay an order through the gateway. Carries a **stable idempotency key** made before the gateway is called, the gateway's reference once known, and a state: starting, open, paid, closed, failed |
| `payment_events` | Every signed message from the gateway: its identifier (unique), kind, what it was about, when received, and **when applied**. A message is finished only when "applied" is set                                 |

Print stock is not counted down when checkout starts. What is free is
the recorded stock less what is held or taken, read under a lock on the
print size; a reservation that is released gives the stock back by
ceasing to count.

### Starting

1. The cart page carries a submission key. Posting it twice (a double
   press, a retry, the Back button) finds the same order and goes on
   from wherever that order is.
2. **One short transaction:** lock the originals and print sizes in a
   fixed order; check each original is available with no reservation and
   each print size has enough free; write the order, its lines, its
   reservations (held) and a checkout (starting) with its idempotency
   key. Commit.
3. **Outside any transaction:** ask the gateway for a payment page for
   this checkout, sending the idempotency key, the order's reference,
   its lines as written, the allowed country, and the time the page is
   to close.
4. **One short transaction:** record the gateway's reference and the
   page's address; the checkout is open. Send the visitor there.

### When step 3 or 4 fails

| What happened                                                                   | What is true                                             | What is done                                                                                                                                                                                                                                            |
| ------------------------------------------------------------------------------- | -------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The gateway refuses the request outright                                        | No payment page exists                                   | The checkout is failed, the reservations released, and the visitor told to try again                                                                                                                                                                    |
| The gateway does not answer, answers with a server error, or the answer is lost | A payment page **may** exist                             | The checkout stays "starting" and the reservations stay held. The visitor is asked to try again; her retry, and the reconciliation run, ask again **with the same idempotency key**, which yields the same page if one was made, and never a second one |
| The application stops between steps 3 and 4                                     | A payment page exists that the site has no reference for | The same: "starting" with a key but no reference is exactly this case, and asking again with the key recovers the reference                                                                                                                             |
| The visitor has given up, and a "starting" checkout is still unsettled          | Unknown                                                  | Reconciliation recovers the page with the key and then closes it at the gateway (below). Until that succeeds the reservation is kept                                                                                                                    |

### Closing

A reservation's time running out **proves nothing** about the payment.
It only means it is time to close the payment page.

- A held reservation is released only when its checkout is **known to be
  closed at the gateway**: the gateway's signed "expired" message has
  been applied; or the site asked the gateway to close the page and the
  gateway confirmed it; or the gateway, asked directly, says the page is
  closed and unpaid; or the gateway refused outright to make a page at
  all.
- If the gateway says the page was **paid**, that is a payment, however
  late, and is applied as one.
- If the gateway **cannot be reached**, the reservation is kept and the
  attempt is repeated on the next run. A piece held this way for longer
  than a set time is brought to the studio's attention; it is not given
  up automatically. Holding a piece a little too long is preferred to
  selling it twice.
- The same rule serves cancelling an unpaid order in the studio and
  withdrawing a quote (section 9): close at the gateway first, release
  after.

The payment page is asked to close after 30 minutes, the shortest
Stripe allows (to be confirmed from its documentation when the adapter
is written); the site begins closing at that time plus a margin.

## 6. Payments

### One way to change an order's payment state

Webhook messages and reconciliation both end in the **same function**,
given the facts as the gateway states them (which checkout, its status,
whether paid, the amount, the currency, any refunds). It:

1. Locks the order.
2. Checks the facts belong to it: the gateway's reference is this
   order's checkout; the currency is the order's; the amount before tax
   and the shipping are the order's; the payment is of the kind expected
   and is complete.
3. Makes the change the facts call for, if the order is not already
   there. Every change is conditional on the state it starts from, so
   doing it twice, or in the other order, changes nothing more.
4. Anything that does not add up (a wrong amount or currency, a paid
   page for an order that is closed, a reference that belongs to another
   order) makes the order **need attention**, keeps what it holds, and
   tells the studio. Nothing is marked paid and nothing is released on
   facts that do not add up.

Paying takes the reservations (held → taken), marks the original Sold
and counts the prints, in the same transaction as the order's change.

### The webhook

- One address, outside the session and the form-token check, limited in
  rate. The signature is verified on the raw message before anything is
  read or written.
- The message is stored in `payment_events`. Then it is applied, through
  the function above, and marked applied **in the same transaction as
  its effects**.
- If applying fails, the gateway is told so (it sends again) and the
  message stays stored and unapplied.
- A message whose identifier is already stored is **not** skipped on
  that ground: if it has not been applied, it is applied now. Only one
  that is stored and applied is answered and left alone.
- Messages may come twice or in any order; the function makes that
  harmless. Where a message's own contents may be stale, the facts are
  asked for afresh from the gateway before they are applied.

### Reconciliation

A scheduled run, through the same function:

- applies any stored message that was never applied;
- settles every checkout still "starting" (section 5);
- asks the gateway about every open checkout past its closing time, and
  closes or applies it;
- reports, without acting, anything it cannot settle.

It can also be run by hand for one order from the studio's order screen
("Check this payment again"), in plain words.

### Refunds

Made in Stripe's dashboard. The gateway's message records the amount on
the order: partly refunded, or refunded. **A refund never makes a sold
original available again**, and never gives print stock back; Cornelia
decides that herself, by hand.

### Tax

Every order has a tax amount. The interface lets the gateway work the
tax out on its own page; the order's amount before tax and its shipping
are what the site checks, and the tax the gateway charged is recorded
from the gateway's facts. Which strategy is used is configuration, not
code. The fake gateway charges none.

### The interface and its two implementations (`D-004`)

Open a payment page (with an idempotency key); state the facts of a
checkout; close a checkout; verify and read a message. Nothing outside
the Stripe implementation knows Stripe's names for things, and nothing
shown to Cornelia does either.

The fake gateway behaves the same without keys, and can be told by tests
to do each awkward thing: not answer, answer after having made the page,
send a message twice, send messages out of order, pay after the page
should have closed, state a wrong amount. It is the default wherever no
key is set and cannot be chosen in production.

Stripe's library for PHP is the one new dependency, used to sign,
verify and call correctly. Keys live in Doppler only.

## 7. Integrity cases

Each has explicit handling and a test; the concurrent ones use a second
database connection, as `SaveWhilePhotoSizesAreMadeTest` does. The
transactions that read and then lock use the READ COMMITTED helper
(`D-118`, `D-157`).

| Case                                                                      | Handling                                                                                                                                  |
| ------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| Two visitors start checkout for the same original at once                 | The row lock orders them; the second finds a reservation and is told the piece is being bought. The database's own rule is the last guard |
| Two visitors want the last print of a size                                | Free stock is read under the print size's lock; the second is told it has just sold out                                                   |
| The checkout form is sent twice                                           | The submission key finds the same order; one reservation, one checkout                                                                    |
| The gateway times out or answers ambiguously while a page is being made   | Section 5: kept as "starting", asked again with the same key                                                                              |
| The application stops after the page is made and before it is recorded    | Section 5: recovered with the key                                                                                                         |
| The same message arrives twice                                            | Applied once; the second finds it applied                                                                                                 |
| Messages arrive out of order ("expired" after "paid", or the reverse)     | Conditional changes; "paid" is never undone by "expired"                                                                                  |
| A message is received and the application stops before its effects commit | It is stored and unapplied; the gateway's next delivery or reconciliation applies it                                                      |
| The amount, currency, payment status or order does not match              | Needs attention; not paid; nothing released                                                                                               |
| The page expires unpaid                                                   | The "expired" message, or reconciliation's own question, closes the checkout; then the reservation is released                            |
| Payment is confirmed late, after the hold's time has passed               | The reservation was never released on time alone, so the piece is still the buyer's; applied as paid                                      |
| The gateway cannot be reached when a hold's time has passed               | The hold is kept; retried; brought to attention after a set time                                                                          |
| A full or partial refund                                                  | Recorded; the original stays Sold                                                                                                         |
| A price changes, or a piece leaves the site, while it is in a cart        | Read again at checkout; the visitor is shown what changed                                                                                 |
| The shop is turned off after checkout has started                         | The payment is honoured: the order has its own copy                                                                                       |
| Cornelia edits, or marks Sold, a piece that is held                       | The studio shows the hold; marking it Sold by hand is refused while it lasts                                                              |
| A forged message is posted to the webhook                                 | Refused on signature before anything is read or written                                                                                   |
| A quote is paid twice, or after it was withdrawn or replaced              | Section 9                                                                                                                                 |

## 8. States

Kept apart in the data, shown to Cornelia as one plain status with what
to do next.

| Kept apart      | Values                                                  |
| --------------- | ------------------------------------------------------- |
| Payment         | waiting, paid, partly refunded, refunded, not completed |
| Sending         | nothing to do yet, to send, sent                        |
| Cancelled       | when, and by whom                                       |
| Needs attention | why, in plain words, and what was done about it         |

What she sees is one of: Waiting for payment · To send · Sent · Not
completed · Cancelled · Refunded (or "Partly refunded") · **Needs your
attention**, each with a sentence. The wording is settled with her in
the usability exercise.

## 9. Made to order: requests, quotes and orders

Three different things, kept as three records.

| Record                                    | What it is                                                                                                                                                                                         |
| ----------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `commission_themes`, `commission_options` | What Cornelia offers: description, photographs, base price, option groups with price adjustments, lead time, and whether it is **ordered directly** or **by request**                              |
| `commission_requests`                     | What a visitor asked for: the theme, the options she chose, her words, her name and address for a reply. Its own copy of the options as they were                                                  |
| `commission_quotes`                       | What Cornelia agreed to make and for how much: description, options, price, conditions, how long the offer stands. **Its own copy of everything**, so a later change to the theme changes no quote |
| `orders`                                  | A quote that was paid for (or a direct purchase), like any other order                                                                                                                             |

**A direct theme** goes through the builder into the cart and is paid
like anything else.

**A theme by request:**

1. The visitor chooses options, sees an indicative price worked out on
   the server, and sends a request. Nothing is paid or held. The form
   has the same protections as Contact (`D-147`).
2. Cornelia sees the request in the studio with what was chosen. She
   writes to the visitor from her own email (the address is there to
   copy, and "Reply by email" opens her mail program); the site keeps no
   conversation.
3. She **accepts** (writing the quote: description, price, conditions,
   until when), **adjusts** the price in doing so, or **declines** with
   a short note. Each sends the visitor an email.
4. Accepting sends an **invitation to pay**: a link with a long random
   token, stored only as a hash, valid until the quote's date. The page
   behind it shows the quote and one button, which starts an ordinary
   checkout for exactly that quote.
5. The studio shows whether it has been paid, by the order made from it.

**Guarding a quote:**

- A quote can have one order that is paid or being paid. The database
  enforces it; a second press of the link goes to the same order.
- **Withdrawing or replacing a quote** ends its invitation at once: the
  link no longer offers payment. If a payment page is open for it, the
  page is closed at the gateway first (section 5, "Closing").
- If the gateway says that page was **paid** before it could be closed,
  the payment stands on the terms the buyer saw (the order has its own
  copy), the quote shows as paid, and Cornelia is told plainly what
  happened. If the gateway cannot be reached, the quote shows "being
  withdrawn" until it can.
- An invitation past its date behaves as withdrawn.

Not built: invoices, deposits, instalments, message threads, a customer
list.

## 10. Public pages

| Page                    | Notes                                                                                                     |
| ----------------------- | --------------------------------------------------------------------------------------------------------- |
| Artwork page            | Gains price, print sizes and "Add to cart"                                                                |
| `/cart`                 | Lines, quantities for prints, shipping, total, links to the policy pages, "Check out"                     |
| Checkout hand-off       | A form post that answers with the way to the payment page; on refusal, back to the cart with what changed |
| `/order/{token}`        | The buyer's page: confirming, paid, sent, or "we will be in touch". Not indexed, not in the sitemap       |
| `/made-to-order`        | The themes on the site                                                                                    |
| `/made-to-order/{slug}` | The builder: photographs, option groups, a price from the server, then "Add to cart" or "Send request"    |
| `/quote/{token}`        | The invitation to pay                                                                                     |
| Header                  | A cart link with a count, only when the shop is on                                                        |

All inside the publication boundary: a draft theme, an inactive option
and a price never reach a visitor who may not see them.

Motion uses the existing system as it is (`D-163`): the presets, the
page-level overrides, the right-hand turn reserved for made to order
(`D-142`), a transition `group` if the builder has steps with their own
addresses, and `useOwnPage()` and `useIsLeavingPage()` on every new page
(`D-160`). The order page's repeated look must stop when the page is
left.

## 11. Studio

Kept approachable for Cornelia: plain statuses, one clear next action,
and no Stripe vocabulary.

- **Orders** (owners and administrators): a list with what needs doing
  first; an order's lines, address and history in words; a private note;
  "Mark as sent" with an optional tracking number; "Cancel" for an
  unpaid order; "Check this payment again". An order that needs
  attention says what happened, what the site did, and what she or the
  owner should do, in sentences.
- **Requests and quotes:** a list of requests waiting for her; a request
  with accept, adjust and decline; the quote and whether it is paid;
  withdraw.
- **Made-to-order themes:** an editor on the same save contract and
  photograph parts as a piece (`D-129`).
- **Artwork:** a hold is shown where availability is.
- **Site settings:** flat shipping rate; shop on or off; which pages are
  the shipping, returns and privacy pages.
- **Activity log:** every change, without buyers' addresses.
- **Guide:** chapters for orders and for made to order, with pictures
  made as before (`D-156`); the usability exercise gains tasks for both.

## 12. Emails

To the buyer: order confirmed; order sent; request received; request
declined; your piece is ready to pay for. To the studio: new order;
needs attention; new request. Queued, plain and short.

Order emails are not counted against the ceiling that protects the
studio from strangers' messages (`D-147`): a paid order must always be
announced. They have their own ceiling and a log line when it is
reached. Request emails count as messages from strangers do.

## 13. Depends on the host

Added to [hosting-verification.md](../hosting-verification.md) with this
phase; none blocks local work, and **all must be checked before live
commerce is enabled**.

| Assumption                                                                                             | If it does not hold                                                             |
| ------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------- |
| Row locks, READ COMMITTED and the one-reservation rule behave on the host's database as in development | Two buyers could be let through; checked with the concurrent tests' own queries |
| The host can call Stripe over HTTPS, and Stripe can reach the webhook                                  | The shop cannot run there                                                       |
| The webhook reaches the application unchanged, with its signature header                               | Signature checks fail; visible at once in test mode                             |
| Staging's password protection can leave the webhook address open                                       | Stripe cannot deliver on staging; reconciliation alone would carry it           |
| Cron runs each minute                                                                                  | Closing and reconciliation run late; nothing is released early because of it    |
| Order emails are delivered and not marked as spam                                                      | A sending service would be needed: a cost, so the owner's decision              |

## 14. Work packages

| #   | Package                                                                                                                       | Depends on |
| --- | ----------------------------------------------------------------------------------------------------------------------------- | ---------- |
| 1   | Data model and states; the gateway interface; the fake gateway with its awkward behaviours                                    | —          |
| 2   | Starting, reserving, closing; the one payment function; webhook, messages, reconciliation; refunds. All of section 7 as tests | 1          |
| 3   | **Independent security review of packages 1 and 2**, before anything is built on them                                         | 2          |
| 4   | Cart, artwork page, checkout hand-off, the buyer's page; shop settings and policy pages                                       | 3          |
| 5   | Orders in the studio; order emails                                                                                            | 3          |
| 6   | Made-to-order themes in the studio; the builder; direct purchase                                                              | 4          |
| 7   | Requests, quotes and invitations to pay; their emails                                                                         | 5, 6       |
| 8   | The Stripe implementation, from its current documentation. Unverified until the test-mode checks                              | 3          |
| 9   | Browser coverage, accessibility, guide chapters, exercise tasks. **Independent review of the whole**                          | all        |

**Branch:** `phase-5-shop`, from the Phase 4 branch, with a draft pull
request against it. A fix that belongs to an earlier phase is made on
that phase's branch and merged forward.

## 15. Tests and acceptance

- **PHP:** every row of section 7; the publication boundary for prices,
  themes and options; permissions; signature refusal; money arithmetic.
- **Browser, against the fake gateway:** buy an original, a print, a
  direct made-to-order piece and a quoted one, on a phone and a laptop;
  an abandoned checkout; the "being confirmed" page; the studio's
  screens; the automated accessibility check.
- **Stripe test mode,** by hand and recorded, once the owner has an
  account and keys: one purchase of each kind, a declined card, an
  expired page, a partial and a full refund, a replayed message, a
  timeout. **Until then the Stripe implementation is unverified, and is
  to be described so.** Automated tests never call Stripe.

**Accepted when** (from the brief): a test-mode purchase of an original,
a print and a made-to-order piece succeeds; the original shows Sold; a
failed or abandoned payment releases it; the integrity cases are tested.
Acceptance of anything on the host waits for the hosting checks.

## 16. Risks

| Risk                                                           | Handling                                                                                      |
| -------------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| An original is sold twice                                      | Sections 5 and 7; a hold is never given up on time alone                                      |
| Money is taken and no order shows as paid                      | Stored messages are always applied; reconciliation; needs attention                           |
| A piece is held too long because the gateway cannot be reached | Accepted as the safer failure; brought to the studio's attention                              |
| Stripe's interface differs from what was assumed               | Read at build time; everything Stripe-specific in one implementation; unverified until tested |
| Orders and quotes are more for Cornelia to learn               | Plain statuses, one next action, guide chapters, exercise tasks                               |
| Buyers' details in a public-repository project                 | Never in logs, tests, fixtures or screenshots; made-up buyers only                            |
| Scope grows (invoices, accounts, tax rules)                    | Section 2's right-hand column; anything else is a new decision                                |
