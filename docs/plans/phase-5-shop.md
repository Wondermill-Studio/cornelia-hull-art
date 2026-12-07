# Phase 5 plan: shop and made to order

**Status: proposed, not approved. Nothing in it is built, and nothing may
be built until the owner approves it (`D-159`).** Written 7 December 2026
at the owner's request. The owner's decisions it depends on are in
[section 3](#3-decisions-for-the-owner); each has a recommendation, and a
recommendation is not a decision.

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

| In                                                                 | Out (later, or never here)                            |
| ------------------------------------------------------------------ | ----------------------------------------------------- |
| Prices and "Add to cart" on the artwork page                       | Customer accounts, order history for buyers           |
| Cart, kept in the visitor's session                                | Auctions, PayPal, a second gateway                    |
| Checkout through Stripe's hosted page; a fake gateway for tests    | Calculated or international shipping                  |
| Holds on originals; stock for prints                               | Discount codes, gift cards, gift wrapping             |
| The signed webhook, and a reconciliation run as its safety net     | A refund button in the studio (see decision 8)        |
| Orders in the studio: list, detail, notes, mark sent, cancel       | Printing or fulfilment services                       |
| Emails: to the buyer, and to the studio                            | Tax calculation, unless decision 4 asks for it        |
| Made-to-order themes in the studio; the builder on the public site | 3D viewers; any change to the photo pipeline          |
| Site settings: shipping rate, shop on or off                       | Live Stripe keys and the production webhook (Phase 6) |

The visual design of the new pages follows the existing parts and
tokens. Refinement of how they look and move belongs to the design
refinement milestone that follows this phase (`D-158`), not to this plan.

## 3. Decisions for the owner

Ordered by how much of the plan each one changes. Decisions 1 to 4 shape
the data model and must be made before work starts; the others can be
made during the phase, and the plan names a default so that work is not
held up.

| #   | Decision                                 | Choices                                                                                                                                                                                                                                                               | Recommendation and why                                                                                                                                                                                                                                                                                          |
| --- | ---------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | **How a made-to-order piece is ordered** | (a) Paid in full at checkout, like anything else (`D-010`, provisional). (b) A request first: the visitor chooses options and describes what she wants; Cornelia accepts, declines or adjusts the price; the visitor is sent a link to pay. (c) Each theme says which | **(c), built as (b) plus a per-theme "can be ordered straight away" switch.** A piece painted to a stranger's description may need a conversation, a reference picture, or a "no"; paying first makes every one of those a refund. The payment link reuses the same checkout, so (c) costs little more than (b) |
| 2   | **Pictures from the visitor**            | (a) None through the site; Cornelia asks by email after the request. (b) The visitor uploads reference pictures with the request                                                                                                                                      | **(a) for this phase.** Uploads from strangers need their own limits, scanning and storage rules; email already works                                                                                                                                                                                           |
| 3   | **The Stripe account**                   | Whose account it is, the name buyers see on their statement, and who can sign in to its dashboard                                                                                                                                                                     | The owner's to say. Test-mode keys go into Doppler `dev` by the owner's hand; the plan needs no live key before Phase 6                                                                                                                                                                                         |
| 4   | **Sales tax**                            | (a) No tax line; prices are what the buyer pays. (b) Stripe's own tax product works it out (it has a fee, and needs tax registrations entered at Stripe). (c) One fixed rate                                                                                          | **Not the steward's to recommend**: it depends on where the business is registered and what it owes. The plan stores a tax amount on every order, zero under (a), so (b) can be turned on later without changing orders                                                                                         |
| 5   | **Shipping**                             | Re-confirm `D-011`: one flat rate per order, United States only. Also: is collection in person offered, and is shipping free above some total                                                                                                                         | **Flat rate per order, United States only, no collection, no threshold**, as decided before. Stripe's page collects the address and refuses others                                                                                                                                                              |
| 6   | **Prints**                               | Who makes and posts a print, how long it takes, and whether stock is counted                                                                                                                                                                                          | The studio already records an optional stock number per print size. Default: where a number is recorded it is counted down and the size shows "Sold out" at zero; where none is, the print is always available                                                                                                  |
| 7   | **When an original is held**             | (a) When checkout starts, for as long as Stripe's page stays open. (b) As soon as it is put in a cart                                                                                                                                                                 | **(a).** A cart costs nothing to fill, so (b) lets anyone take pieces off sale. Stripe's page cannot be made to close sooner than 30 minutes, so the hold is 30 minutes and a little more                                                                                                                       |
| 8   | **Refunds and cancelling**               | (a) Refunds are made in Stripe's dashboard; the site records them when Stripe says so. (b) A refund button in the studio                                                                                                                                              | **(a).** Refunds are rare and consequential; Stripe's dashboard is built for them, and a button here is another way to move money that must be secured and tested. The returns policy itself is the owner's to write                                                                                            |
| 9   | **Ways to pay**                          | (a) Cards and the wallets Stripe shows with them, which answer at once. (b) Also bank debits and other methods that settle days later                                                                                                                                 | **(a).** A payment that settles later means holding an original for days on a promise                                                                                                                                                                                                                           |
| 10  | **Who sees orders**                      | Orders hold buyers' names and addresses. Owners and administrators; or editors too                                                                                                                                                                                    | **Owners and administrators**, as for messages (`D-146`). Also to decide: how long a completed order's address is kept                                                                                                                                                                                          |
| 11  | **Emails**                               | Who is told of a new order; whether the buyer is told when it is sent; the wording                                                                                                                                                                                    | Default: the buyer gets a confirmation and a "sent" email; the site's contact address gets "new order". Wording drafted for the owner to edit                                                                                                                                                                   |
| 12  | **Policy pages**                         | Shipping, returns and privacy pages are needed before money is taken                                                                                                                                                                                                  | They are ordinary pages made in the studio; the text is the owner's. The checkout links to them when they are on the site                                                                                                                                                                                       |
| 13  | **The payment interface**                | Re-confirm `D-004`: our own small interface with a Stripe driver and a fake one, not an open-source payments package                                                                                                                                                  | **Keep `D-004`.** It adds one dependency, Stripe's own PHP library, to sign and read its messages correctly                                                                                                                                                                                                     |
| 14  | **Stripe on staging**                    | The Phase 3 staging outline has no Stripe keys at all. For this phase staging needs test-mode keys and a test webhook                                                                                                                                                 | **Test-mode keys only on staging**, added when this phase is deployed there, with the owner's approval then                                                                                                                                                                                                     |

Already decided and assumed here: shoppers do not sign in (`D-006`); the
shop can be turned off in site settings (brief); prices appear on the
public site when the shop is on (`D-131`); a sold piece stays on the site,
marked Sold (brief).

## 4. How buying works

1. **Artwork page.** With the shop on, an available original shows its
   price and "Add to cart"; each print size shows its price. A piece that
   is on hold says so and cannot be added.
2. **Cart.** Kept in the visitor's session on the server; no account, no
   cart table. It holds only references and quantities, never prices. An
   original can be in it once.
3. **Checkout starts.** One request, one database transaction: every
   price is read again from the database; each original is locked,
   checked to be available, and held; print stock is taken; an order is
   written as "waiting for payment" with its own copy of every
   description and price. If anything changed since the cart was filled
   (a price, a sold piece), nothing is held and the visitor is shown what
   changed.
4. **Stripe's page.** The visitor is sent to Stripe with the order's lines
   as written in step 3. Stripe collects the email, the shipping address
   and the card. No card detail touches this site.
5. **Paid.** Stripe's signed message is the only thing that marks the
   order paid (section 6). The original becomes Sold, the hold ends, and
   the emails are queued.
6. **Back on the site.** The visitor returns to a page for her order at an
   address that cannot be guessed. If Stripe's message has not arrived
   yet the page says the payment is being confirmed and checks again; it
   never claims "paid" on its own.
7. **Not paid.** If she leaves, or the payment fails, Stripe's page
   expires; the hold and the print stock are released and the order is
   closed as "not completed".

## 5. Data model

Money is whole cents. New tables only; `artworks` and `print_options`
gain no column except where noted.

| Table                 | Holds                                                                                                                                                                                              |
| --------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `orders`              | Number shown to people, unguessable token for the buyer's page, state, email, name, shipping address, subtotal, shipping, tax, total, gateway and its reference, times of each change, studio note |
| `order_items`         | Kind (original, print, made to order), the listing it came from, its own copy of title and description, chosen options, quantity, unit price                                                       |
| `artwork_holds`       | Artwork, order, expiry. One live hold per artwork, enforced by the database                                                                                                                        |
| `payment_events`      | Every message from the gateway: its identifier (unique), kind, order, when received, when applied. The record that makes a repeated message harmless                                               |
| `commission_themes`   | A made-to-order listing: title, slug, description, base price, lead time, state, whether it can be ordered straight away (decision 1). Photographs as for a piece                                  |
| `commission_options`  | A choice in a theme: group, label, price adjustment, order, active                                                                                                                                 |
| `commission_requests` | Only under decision 1(b) or (c): the theme, chosen options, the visitor's words and contact, state, the agreed price, and the order made from it                                                   |

Order states: waiting for payment → paid → sent; or waiting for payment
→ not completed; or paid → cancelled or refunded. One further state,
**needs attention**, for the cases in section 7 that a person must
settle. Every change of state is a conditional update, so it happens
once.

Print stock is taken from `print_options.stock` when checkout starts and
given back if the order is not completed.

## 6. Payments

- **The interface** (`D-004`): start a checkout for an order and get an
  address to send the visitor to; read and verify a message; ask the
  gateway what became of an order; close a checkout early. Two drivers:
  Stripe, and a fake one that behaves the same without keys, for
  development, the PHP tests and the browser tests.
- **Stripe Checkout**, the hosted page. Lines are sent with their prices
  at the time, so nothing is kept in step with a catalogue at Stripe.
- **The webhook** is one address outside the session and the form-token
  check. It verifies Stripe's signature on the raw message before reading
  anything, writes the message to `payment_events`, and answers quickly;
  a message seen before is answered and ignored. The amount Stripe says
  was paid is compared with the order's total; a difference never marks
  the order paid.
- **Reconciliation.** A scheduled run asks Stripe about every order still
  waiting for payment after its checkout should have ended, and applies
  the answer through the same code as the webhook. So a message that
  never arrives delays an order by minutes; it does not lose it.
- **Holds end three ways:** payment, Stripe's "expired" message, or the
  scheduled run. A hold past its expiry is also ignored wherever
  availability is read, so correctness never waits for the scheduler.
- **Keys** live in Doppler only. Test-mode keys in `dev` (and later
  `stg`); live keys in Phase 6. The fake gateway is the default wherever
  no key is set, and cannot be selected in production.
- Stripe's current interface is to be read from its documentation when
  the driver is written, not assumed from memory.

## 7. Integrity cases

Each has explicit handling and a test. The transactions that read and
then lock use the same READ COMMITTED helper as saves do (`D-118`,
`D-157`), for the reason found on 7 December.

| Case                                                                                              | Handling                                                                                                                                                                              |
| ------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Two visitors start checkout for the same original at once                                         | The artwork's row is locked; the second finds a live hold and is told the piece is being bought by someone else. A unique index is the last guard                                     |
| The hold has expired and the piece is held or sold to another, and then the first payment arrives | The late order is not given the piece. It becomes "needs attention", the studio is told at once, and the buyer's page says the studio will be in touch. A person refunds it at Stripe |
| The same message arrives twice, or out of order                                                   | `payment_events` makes the second a no-op; state changes are conditional, so "expired" after "paid" changes nothing                                                                   |
| The message is late                                                                               | The buyer's page waits and checks; reconciliation applies it                                                                                                                          |
| The message never arrives                                                                         | Reconciliation                                                                                                                                                                        |
| The amount paid differs from the order                                                            | "Needs attention"; never marked paid                                                                                                                                                  |
| A price changes while a piece is in a cart                                                        | Read again at checkout; the visitor is shown the new price and asked to go on                                                                                                         |
| A piece is taken off the site, or the shop is turned off, mid-way                                 | Before checkout: removed from the cart with a message. After checkout has started: the payment is honoured, because the order has its own copy                                        |
| Cornelia edits or marks Sold a piece that is on hold                                              | The studio shows the hold and who it waits for; marking it Sold by hand is refused while the hold lives. The rule is settled with her wording                                         |
| The last print of a size is wanted by two visitors                                                | Stock is taken under a lock when checkout starts; the second is told it has just sold out                                                                                             |
| A refund is made at Stripe                                                                        | Its message marks the order refunded. The piece does **not** return to Available by itself; Cornelia decides                                                                          |
| Someone posts forged messages to the webhook                                                      | Refused on signature before anything is read or written; the address is rate-limited                                                                                                  |

## 8. Public pages

| Page                    | Notes                                                                                                                                   |
| ----------------------- | --------------------------------------------------------------------------------------------------------------------------------------- |
| Artwork page            | Gains price, print sizes and "Add to cart". No change to photographs or the view selector                                               |
| `/cart`                 | Lines, quantities for prints, shipping, total, "Check out". Works on a phone first                                                      |
| Checkout hand-off       | A form post that answers with the redirect to Stripe; on refusal, back to the cart with what changed                                    |
| `/order/{token}`        | The buyer's page: confirming, paid, sent, or needs attention. Not indexed, not in the sitemap, no personal detail beyond what she typed |
| `/made-to-order`        | The themes on the site                                                                                                                  |
| `/made-to-order/{slug}` | The builder: photographs, option groups, a running price worked out on the server, then "Add to cart" or "Send request" (decision 1)    |
| Header                  | A cart link with a count, only when the shop is on                                                                                      |

All of it stays inside the publication boundary: a draft theme, an
inactive option and a price are never sent to a visitor who may not see
them. The cart count must not make every public page uncacheable or
slow; it is read from the session the pages already have.

Motion uses the existing presets and the page-level overrides
([motion.md](../motion.md)); the made-to-order builder takes the
right-hand turn that was reserved for it (`D-142`). No new motion
mechanism is planned.

## 9. Studio

- **Orders** (owners and administrators, decision 10): a list with what
  needs doing first; an order's lines, address and history; a private
  note; "Mark as sent" with an optional tracking number; "Cancel" for an
  unpaid order. "Needs attention" orders say plainly what happened and
  what to do.
- **Made-to-order themes:** an editor on the same save contract and
  photograph parts as a piece (`D-129`): drafts save themselves, a
  published theme changes only on Save. Option groups with price
  adjustments. Under decision 1, a list of requests with accept, decline
  and "send payment link".
- **Artwork:** the hold shown where availability is; the "On hold" state
  stays the shop's to set.
- **Site settings:** flat shipping rate; shop on or off. With the shop
  off, the public site is as it is today.
- **Activity log:** every order change and every theme change, without
  buyers' addresses.
- **Guide:** a chapter for orders and one for made to order, with pictures
  made as before (`D-156`).

## 10. Emails

To the buyer: order confirmed; order sent; under decision 1, "request
received" and "your piece is ready to pay for". To the studio: new order;
needs attention; new request. All queued, all plain and short.

Order emails are **not** counted against the ceiling that protects the
studio from strangers' messages (`D-147`); a paid order must always be
announced. They get their own, higher ceiling and a log line when it is
reached.

## 11. Depends on the host

To be added to [hosting-verification.md](../hosting-verification.md) when
the plan is approved; none blocks local work.

| Assumption                                                                     | If it does not hold                                                          |
| ------------------------------------------------------------------------------ | ---------------------------------------------------------------------------- |
| The host can call Stripe over HTTPS, and Stripe can reach the webhook (row 21) | The shop cannot run there; found on staging before any live key exists       |
| The webhook reaches the application unchanged, with its signature header       | Signature checks fail; visible at once in test mode                          |
| Staging's password protection can leave the webhook address open               | Stripe cannot deliver on staging; reconciliation alone would carry the tests |
| Cron runs each minute (row 9)                                                  | Holds and reconciliation run late; correctness does not depend on it         |
| Order emails are delivered and not marked as spam (row 18)                     | A sending service would be needed: a cost, so the owner's decision           |

## 12. Work packages

Each ends in commits on the phase branch and is reviewed before the
next. Independent review at the two marked points.

| #   | Package                                                                                                    | Depends on      |
| --- | ---------------------------------------------------------------------------------------------------------- | --------------- |
| 1   | Data model, states, the gateway interface and the fake gateway                                             | Decisions 1 – 4 |
| 2   | Checkout start, holds, print stock, expiry; the integrity cases as PHP tests with a second connection      | 1               |
| 3   | Webhook, `payment_events`, reconciliation, the Stripe driver in test mode. **Independent security review** | 2, decision 3   |
| 4   | Cart, artwork page, checkout hand-off, the buyer's page                                                    | 2               |
| 5   | Orders in the studio; emails; settings                                                                     | 3               |
| 6   | Made-to-order themes in the studio                                                                         | 1               |
| 7   | The builder, and requests if decision 1 asks for them                                                      | 4, 6            |
| 8   | Browser coverage, accessibility, guide chapters. **Independent review of the whole**                       | all             |

**Branch:** `phase-5-shop`, from the Phase 4 branch, with a draft pull
request against it when the owner asks, as for Phase 4 (`D-136`). The
three phases stay separately reviewable.

## 13. Tests and acceptance

- **PHP:** every row of section 7, the concurrent ones with a second
  database connection as in `SaveWhilePhotoSizesAreMadeTest`; the
  publication boundary for prices, themes and options; permissions;
  signature refusal; money arithmetic.
- **Browser, against the fake gateway:** buy an original, a print and a
  made-to-order piece on a phone and a laptop; an abandoned checkout
  releases the piece; the late-message page; the studio's order screens.
- **Stripe test mode,** by hand and recorded: one purchase of each kind,
  a declined card, an expired checkout, a refund, a replayed message.
  Automated tests never call Stripe.

**Accepted when** (from the brief): a test-mode purchase of an original,
a print and a made-to-order piece succeeds; the original shows Sold; a
failed or abandoned payment releases it; the integrity cases are tested.
Acceptance on the host waits for the hosting checks and staging.

## 14. Risks

| Risk                                                               | Handling                                                                                     |
| ------------------------------------------------------------------ | -------------------------------------------------------------------------------------------- |
| An original is sold twice                                          | Section 7, rows 1 and 2; the one case that ends in a person's hands is made loud, not silent |
| Money is taken and no order shows as paid                          | Reconciliation; "needs attention"; the studio is emailed                                     |
| Stripe's interface differs from what was assumed                   | Read the documentation at build time; keep everything Stripe-specific inside one driver      |
| The orders screen is one more thing for Cornelia to learn          | One list, plain words, a guide chapter; watched in a later usability session                 |
| Buyers' addresses are personal data in a public-repository project | Never in logs, tests, fixtures or screenshots; made-up buyers only; retention decided (10)   |
| Order email lands in spam on shared hosting                        | Tested on staging; a sending service is the owner's decision                                 |
| Scope grows (discounts, accounts, tax rules)                       | Section 2's right-hand column; anything else is a new decision                               |
