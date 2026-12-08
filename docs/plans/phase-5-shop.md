# Phase 5 plan: shop and made to order

**Status: approved as amended by the owner on 7 December 2026, for local
implementation with the fake gateway (`D-164`).** Proposed the same day;
the owner answered its fourteen questions and asked for the payment
design to be strengthened before anything is built (`D-165`), which
sections 5 to 8 now do. Later the same day he added business
requirements and the longer direction (`D-170` to `D-177`); section 3
says which of them are built now, which only shape the design, and which
are for later. No live transaction is authorised. Nothing is
merged or deployed, and no payment account is created or configured by
the steward.

What the phase must deliver is set by the
[brief](../project-brief.md#shop): a cart, Stripe Checkout, the webhook,
orders in the studio, confirmation emails, made-to-order series and their
builder, flat shipping, and holds on originals.

## 1. Goal

A visitor can buy an original or a print, or order a made-to-order piece,
without an account, and pay through Stripe. Cornelia sees each order in
the studio and marks it sent. No piece can be sold twice, and no order is
marked paid on anything but the payment provider's signed word.

## 2. Scope

| In                                                                                             | Out (later, or never here)                            |
| ---------------------------------------------------------------------------------------------- | ----------------------------------------------------- |
| Prices and "Add to cart" on the artwork page                                                   | Customer accounts, order history for buyers           |
| Cart, kept in the visitor's session                                                            | Auctions, PayPal, a second gateway                    |
| Checkout through Stripe's hosted page; a fake gateway for tests                                | Calculated or international shipping; collection      |
| Holds on originals; stock for prints                                                           | Discount codes, gift cards, free-shipping thresholds  |
| The signed webhook, and reconciliation through the same code                                   | A refund button in the studio                         |
| Orders in the studio: list, detail, notes, mark sent, cancel                                   | Printing or fulfilment services                       |
| Emails to the buyer and to the studio                                                          | Pictures uploaded by visitors                         |
| Made-to-order series with styles; individual commissions; requests, quotes, invitations to pay | Invoicing, a customer database, message threads       |
| Site settings: shipping rate, shop on or off; places for the policy pages                      | Payment methods that settle days later                |
| Room for a tax amount worked out by the gateway                                                | Live Stripe keys and the production webhook (Phase 6) |

The visual design of the new pages follows the existing parts, tokens
and motion presets (`D-163`). Refinement belongs to the design refinement
milestone that follows this phase (`D-158`).

## 3. What is decided, and what is not

### Decided by the owner (`D-164`)

| #   | Matter             | Decision                                                                                                                                       |
| --- | ------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Made to order      | Both ways, chosen per series: a request that Cornelia approves and prices before an invitation to pay, or a direct purchase                    |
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
| Who prints and posts a print, and how long it takes                       | Nothing is promised on the site; a lead time can be written per print size or series when it is known                                                                      |
| How long buyers' details are kept                                         | Nothing removes them. Orders are built so that an address can later be removed without breaking the order's record                                                         |
| The text of the shipping, returns and privacy pages                       | The pages are ordinary studio pages; checkout links to them when they are on the site. The shop cannot be turned on in production without them (a launch check, Phase 6)   |

### Three ways to buy, and what is staged (`D-170` to `D-177`)

Cornelia will operate the shop and receive its proceeds; the Stripe
account is in the end to be hers or her business's, with the owner
arranging technical access (`D-170`). The site is to carry three
different experiences on one set of payment, order and photograph
machinery, without forcing them into one workflow (`D-171`):

1. **Existing work:** an original, or a reproduction of one.
2. **Made to order from a series:** a handcrafted piece from a
   predefined collection (Farmyard Animals, Scenic River Rocks), in a
   chosen style, bought directly or, where the series says so, approved
   by Cornelia before payment.
3. **An individual commission:** a custom piece that needs a
   conversation and an agreed price.

A made-to-order collection is called a **series** everywhere, in words
and in code, so that it is never confused with the site's visual
themes. "Commission" means only the third experience.

| Requirement                                                    | Built in Phase 5                                                                                                                                                                | Shapes the design now, built later                                                                                                   | Deferred                                                          |
| -------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------- |
| Individual commissions (`D-172`)                               | A guided request form with a fixed set of fields and a description; review, accept, adjust, decline; quote; invitation to pay                                                   | —                                                                                                                                    | A form builder; pictures uploaded by the visitor                  |
| Series and styles (`D-173`)                                    | Series, styles, options; a photograph may belong to several styles without a second file; choosing a style shows its first photograph as the main one and its photographs first | —                                                                                                                                    | Highlighting and other presentation polish (refinement milestone) |
| A customer's note on a made-to-order item (`D-174`)            | On the item in the cart and the order; limits, safe handling, configurable refused patterns, the same check before checkout                                                     | —                                                                                                                                    | Analysis of intent; any outside moderation service                |
| Declining a paid made-to-order item with its refund (`D-175`)  | Refunds through Stripe's dashboard, recorded here                                                                                                                               | Refunds are rows of their own, tied to an order and optionally one item; an item can be declined alone                               | The studio action that starts the refund                          |
| Outsourced print fulfilment (`D-176`)                          | Sending is recorded as a shipment, apart from payment; an item records exactly which reproduction was bought                                                                    | A shipment has room for a provider, its reference, status and tracking; an order may have several                                    | Any provider, product mapping, or print-master pipeline           |
| Pages added by developers (`D-177`)                            | The convention, written down, and used for this phase's own pages                                                                                                               | —                                                                                                                                    | A page builder; a blog                                            |
| Auctions as a possibly primary way to sell originals (`D-178`) | Fixed-price purchase                                                                                                                                                            | A piece's **sales method** is kept apart from its availability; an order records where it came from and is not made only from a cart | Bidding, scheduling, bidders' accounts, reserves                  |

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

Further records, shaped by the requirements above:

- **`shipments`**, with the items each carries: who sends it (the studio
  today; a provider one day), the provider's reference if any, status,
  tracking. "Mark as sent" writes one. Payment and sending never share a
  column, and an order may have more than one shipment.
- **`refunds`**: the order, optionally the one item, the amount, the
  gateway's reference and its state. Written from the gateway's messages
  now; a later studio action would write one first, with an idempotency
  key, and wait for the same messages.
- **An item's own state:** each `order_items` row has its own sending
  and declined state and its customer's note, so one item can be
  declined or sent without the others.
- **Where an order came from:** cart, quote; later, an auction. Orders
  are made by one service that takes lines from any of them.
- **A print item** records the print size, its label and the photograph
  it reproduces, by the photograph's lasting identifier, so the exact
  reproduction can be found again. A print master is the preserved
  original on the private disk, never a public WebP.
- **`artworks.sales_method`**: fixed price, or display only; an auction
  later. Only a fixed-price piece needs a price. Availability
  (available, on hold, sold) stays what it is.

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

### After the independent review (`D-183`)

- **One order of locking** in every shop transaction: the order, then
  its pieces, then its print sizes, then what it holds, then its quote.
  Every read that decides a sale is made under its lock. A deadlock is
  tried again a few times; after that the buyer is asked to try again.
- **What follows a payment is written down first.** "Paid", "not
  completed", "refunded" and "needs attention" are rows written in the
  same transaction as the change, then delivered at least once; whoever
  listens must cope with hearing twice.
- **The request first sent to the gateway is stored** and sent again
  exactly, so a changed setting cannot strand a checkout.
- **A fifth final state, "ended".** The studio may end a checkout that
  never got as far as offering its buyer a payment page, once the time
  any such page would have closed has passed. It can never open again,
  and a payment that turned up anyway would need attention.
- **One visitor** may hold three unpaid orders at once, and waits ten
  minutes before holding again a piece whose page they let lapse.
- **Recently paid orders are asked about again** each day for 120 days,
  so a refund or a dispute is learnt even if its message never came.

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

Webhook messages and reconciliation both end in the **same code**
(facts from the gateway; or the gateway's own word that a page is closed,
or that it refused to make one, which come without facts),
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

Paying takes the reservations (held → taken) and marks the original
Sold, in the same transaction as the order's change. A print size's
stock number is how many were put on sale and is never counted down:
what is left is that number less what is held or taken.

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
- Messages may come twice or in any order. A message's own contents
  are never applied: each one makes the site ask the gateway for the
  facts as they stand now, and those are applied. A message whose facts
  cannot be fetched waits and is tried again.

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

Stripe's library for PHP (a dependency since Phase 1, unused until now)
is used to sign, verify and call correctly; nothing new is added. Keys live in Doppler only.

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

## 9. Made to order, and commissions

### Records

| Record                    | What it is                                                                                                                                                                    |
| ------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `series`                  | A made-to-order collection: title, description, base price, lead time, state, general photographs, and whether it is **ordered directly** or **approved first**               |
| `series_styles`           | A style within it (Pig, Sheep, Chicken): label, optional price adjustment, order, active                                                                                      |
| `photograph_series_style` | Which photographs show which styles. One photograph may show several; nothing is stored twice                                                                                 |
| `series_options`          | Other choices, in groups, with price adjustments                                                                                                                              |
| `requests`                | What a visitor asked for and how to reply. Either about a series (with the style and options she chose, as they were) or an individual commission (the guided form's answers) |
| `quotes`                  | What Cornelia agreed to make and for how much: description, options, price, conditions, until when. **Its own copy of everything**; nothing later changes it                  |
| `orders`                  | A quote that was paid for, or a direct purchase                                                                                                                               |

A request, a quote and a paid order are three records and are never
merged (`D-166`).

### A series ordered directly

The series page shows its photographs with the existing viewer, zoom and
publication rules. Choosing a style makes that style's first photograph
the main one and brings its photographs to the front; the others can
still be browsed. The price comes from the server. The visitor may add a
**note** (below), then "Add to cart", and pays like anything else.

### A series approved first, and an individual commission

1. **The request.** For a series: the builder, ending in "Send request".
   For a commission: a guided form at its own address, with a fixed set
   of fields (what kind of piece, the subject, size, when it is needed,
   a budget range, her description, name and email). The fields are
   code, not a form builder. Nothing is paid or held. Both forms have
   Contact's protections (`D-147`).
2. **Cornelia reviews it** in the studio. She writes to the visitor from
   her own email (the address is there to copy; "Reply by email" opens
   her mail program). Reference pictures travel that way. The site keeps
   no conversation, but she can keep private notes on the request.
3. **She accepts** (writing the quote), **adjusts** the price in doing
   so, or **declines** with a short note. Each sends an email.
4. **The invitation to pay:** a link with a long random token, stored
   only as a hash, valid until the quote's date. Its page shows the
   quote and one button, which starts an ordinary checkout for exactly
   that quote.
5. The studio shows whether it has been paid, by the order made from it.

### Guarding a quote

- A quote can have one order that is paid or being paid. The database
  enforces it; a second press of the link goes to the same order.
- **Withdrawing or replacing a quote** ends its invitation at once. If a
  payment page is open for it, the page is closed at the gateway first
  (section 5, "Closing").
- If the gateway says that page was **paid** before it could be closed,
  the payment stands on the terms the buyer saw, the quote shows as
  paid, and Cornelia is told plainly. If the gateway cannot be reached,
  the quote shows "being withdrawn" until it can.
- An invitation past its date behaves as withdrawn.

### The customer's note (`D-174`)

Optional, on a made-to-order item only. It belongs to the item: typed on
the series page, editable in the cart, copied into the order's own
record.

- A length limit, enforced on the server; stored as plain text and
  shown escaped everywhere, emails included.
- A configurable list of refused patterns for clearly unacceptable
  requests, matched on whole words so that an innocent word containing
  one is not refused. A refused note is answered respectfully, saying
  only that Cornelia cannot take this request as written and inviting
  the visitor to rephrase or to write to her.
- The same check runs when the note is typed, in the cart, and again
  when checkout starts.
- **Passing the check is not acceptance.** Cornelia reads every note on
  the order; one she will not make is declined and refunded (through
  Stripe's dashboard in this phase, `D-175`). The series page says that
  she may decline a request.
- No outside service sees a note.

Not built: invoices, deposits, instalments, message threads, a customer
list, a form builder.

## 10. Public pages

| Page                    | Notes                                                                                                       |
| ----------------------- | ----------------------------------------------------------------------------------------------------------- |
| Artwork page            | Gains price, print sizes and "Add to cart" for a fixed-price piece; a display-only piece shows neither      |
| `/cart`                 | Lines, quantities for prints, each made-to-order item's note, shipping, total, policy links, "Check out"    |
| Checkout hand-off       | A form post that answers with the way to the payment page; on refusal, back to the cart with what changed   |
| `/order/{token}`        | The buyer's page: confirming, paid, sent, or "we will be in touch". Not indexed, not in the sitemap         |
| `/made-to-order`        | The series on the site                                                                                      |
| `/made-to-order/{slug}` | A series: photographs, styles, options, note, a price from the server, then "Add to cart" or "Send request" |
| `/commissions`          | The guided request for an individual piece, with words Cornelia can edit above it                           |
| `/quote/{token}`        | The invitation to pay                                                                                       |
| Header                  | A cart link with a count, only when the shop is on                                                          |

All inside the publication boundary: a draft series, an inactive style
or option and a price never reach a visitor who may not see them.

**Pages added in code (`D-177`).** These pages follow one written
convention, [adding-pages.md](../adding-pages.md), made in this phase
from how About, Contact and the gallery already work: a fixed route
registered before her own pages and reserved so that no page she makes
can take its address; the public layout with its scenery and a named
motion preset; optional editable words kept in a studio page that the
code looks up by a fixed key and **creates only if it is missing, never
overwrites**; a place in the sitemap and the navigation that follows
whether the page is on the site. Small helpers only where two pages
would otherwise repeat each other; no page framework.

Motion uses the existing system as it is (`D-163`): the presets, the
page-level overrides, the right-hand turn reserved for commissions
(`D-142`), a transition `group` if a form has steps with their own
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
- **Requests and quotes:** one list of what is waiting for her, for a
  series or an individual commission; a request with her private notes,
  accept, adjust and decline; the quote and whether it is paid;
  withdraw.
- **Series:** an editor on the same save contract and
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

| #   | Package                                                                                                                                                                          | Depends on |
| --- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------- |
| 1   | Data model and states, including shipments, refunds, item states, sales method and where an order came from; the gateway interface; the fake gateway with its awkward behaviours | —          |
| 2   | Starting, reserving, closing; the one payment function; webhook, messages, reconciliation; refunds recorded. All of section 7 as tests                                           | 1          |
| 3   | **Independent security review of packages 1 and 2**, before anything is built on them                                                                                            | 2          |
| 4   | The convention for pages added in code; cart, artwork page, checkout hand-off, the buyer's page; shop settings and policy pages                                                  | 3          |
| 5   | Orders in the studio, with shipments; order emails                                                                                                                               | 3          |
| 6   | Series in the studio (styles, their photographs, options); the series page; the customer's note; direct purchase                                                                 | 4          |
| 7   | Requests for a series and individual commissions; quotes and invitations to pay; their emails                                                                                    | 5, 6       |
| 8   | The Stripe implementation, from its current documentation. Unverified until the test-mode checks                                                                                 | 3          |
| 9   | Browser coverage, accessibility, guide chapters, exercise tasks. **Independent review of the whole**                                                                             | all        |

**Branch:** `phase-5-shop`, from the Phase 4 branch, with a draft pull
request against it. A fix that belongs to an earlier phase is made on
that phase's branch and merged forward.

## 15. Tests and acceptance

- **PHP:** every row of section 7; the publication boundary for prices,
  series, styles and options; permissions; signature refusal; money arithmetic.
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

## After work package 8

The Stripe implementation is built and **unverified** ([stripe.md](../stripe.md), `D-199` to `D-203`). It differs from this plan in these ways: Laravel's HTTP client with a pinned API version is used, not Stripe's PHP library; a refusal is confirmed against Stripe's list of pages before it stands; nothing is posted after a page's closing time; an answer of 500 is remembered by Stripe with the request's key, so such a checkout is settled at its closing time; and a refund cancelled after it went through is recorded as cancelled and needs a person.
