# Final design refinement: plan and disposition register

The owner's assignment of 10 December 2026, "Final Design Refinement,
Frontend Quality and Launch Readiness". It follows the
[design audit](../design-audit.md) and the baseline verification of
`design-refinement-themes` at `fa80ccb`, which the owner accepted as the
engineering baseline (`D-237`).

The audit stays the record of what was seen and why. This document says
what the owner decided to do about each recommendation, how the work is
organised, and, as it is done, what became of it. Where a disposition here
differs from the audit's proposal, the disposition wins.

## 1. What must not change

The owner is pleased with the site as it looks and works. The aim is
better reliability, accessibility, compatibility, usability and
maintainability, with the experience undiminished. Kept as they are:

- All five themes; the signature, typography, colour relationships and
  painterly scenery.
- The home page hero; the desktop featured carousel and its lower-left
  picker.
- The gallery's composition and its gesture-driven photograph transitions.
- Authored thumbnails and masks.
- The approved motion and page choreography.
- The shared exhibition components.
- The writing voice and the restrained presentation of commerce.

A working component is not redesigned because another design is possible.
Where an optional change could plausibly harm the present experience, the
present implementation stays.

## 2. Disposition register

**State** is filled in as work is done: _planned_, _done_ (built and
checked by the means named in section 5), _partly_, _dropped_ (with the
reason), _deferred_.

### A. Reliability and graceful recovery

| ID           | Owner's disposition                                                                                                                                                                                                                                                                                                                                                                                                                                                                | Package | State |
| ------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------- | ----- |
| AU-02        | Adopt. Themed presentation and recovery for a page that fails (keeping the shell where possible), first-document failures, unavailable pages, maintenance, authorisation failures, expired sessions and connection problems. Keep unsaved input where reasonably possible. Tell temporary failures from permanent refusals. Never replay a consequential or non-idempotent operation automatically. Build on the not-found page and existing components, not a new visual language | A1      | done  |
| AU-03        | Adopt. No uncontrolled retries from the gallery or the Studio's save queue. Keep the existing payment, save queue, upload and navigation safeguards                                                                                                                                                                                                                                                                                                                                | A1      | done  |
| AU-14        | Adopt                                                                                                                                                                                                                                                                                                                                                                                                                                                                              | A1      | done  |
| AU-16        | Baseline done. Revisit `slides[shown]`: if it is a real defensive gap, guard it locally with a test; no redesign of the photograph interaction                                                                                                                                                                                                                                                                                                                                     | A1      | done  |
| AU-31        | Adopt: processing feedback on commerce actions; pending state in Studio confirmation dialogs                                                                                                                                                                                                                                                                                                                                                                                       | B1, A2  | done  |
| AU-56        | Adopt, whatever production's rendering strategy turns out to be. Motion unchanged                                                                                                                                                                                                                                                                                                                                                                                                  | A1      | done  |
| AU-64 (part) | Functional part only: a failed theme switch must not reload away unsaved form input. The decorative waiting effects are deferred                                                                                                                                                                                                                                                                                                                                                   | A1      | done  |

### B. Commerce correctness and clarity

No change to transactional semantics, payment authority or inventory
safeguards rides along with any of these.

| ID           | Owner's disposition                                                                                                                                                                                        | Package | State                                           |
| ------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------- | ----------------------------------------------- |
| AU-01, AU-28 | Adopt together. No checkout while a quantity or note is unsaved; say what must be saved. Explicit confirmation of edits, not silent submission. Quantity, stock limit, saved value and validation truthful | B1      | done                                            |
| AU-05        | Adopt: the quote's total (with shipping) shown while composing and read back before sending. No extra confirmation threshold by value                                                                      | B2      | done                                            |
| AU-11        | Adopt: the exact item and the refund amount in consequential order actions                                                                                                                                 | B2      | done                                            |
| AU-29, AU-30 | Adopt. An email is said to have been sent only where the application can support the statement                                                                                                             | B1      | done, but no link back to a quote (B1's record) |
| AU-48        | Adopt: price alignment and consistency. Intentional distinctions stay; approved presentation decisions are not reopened without need                                                                       | B1      | done                                            |
| AU-53        | Adopt the applicable edge-state corrections. Anything that depends on tax waits for the tax strategy                                                                                                       | B1, B2  | done; the tax-dependent parts wait              |
| AU-15        | Deferred to payment-provider verification. **An explicit prelaunch requirement**                                                                                                                           | —       | deferred                                        |

### C. Studio usability and accessibility

| ID    | Owner's disposition                                                                                                                                                                                                                            | Package | State                                          |
| ----- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------- | ---------------------------------------------- |
| AU-04 | Adopt: results and refusals appear where the artist can see them, in context or brought into view, without needless scrolling                                                                                                                  | B2      | done                                           |
| AU-06 | Adopt: readable, well-placed notifications; undo messages and toasts never cover dialogs or important controls                                                                                                                                 | A2      | done                                           |
| AU-07 | Adopt: obscured focus, focus restoration after dialogs, the phone menu's first focus                                                                                                                                                           | A2      | done                                           |
| AU-08 | Reproduce first, then correct                                                                                                                                                                                                                  | A3      | done                                           |
| AU-09 | Adopt: the same safeguards for pieces, series and pages. Confirmation before consequential actions (taking off the site, moving to trash); undo only where it is really supported. Escape or a stray dismissal never discards a thumbnail edit | A3      | done                                           |
| AU-10 | Adopt                                                                                                                                                                                                                                          | A2      | done                                           |
| AU-18 | Adopt                                                                                                                                                                                                                                          | A2      | done                                           |
| AU-24 | Adopt: the sidebar's important controls reachable on short screens                                                                                                                                                                             | A2      | done; one residue at 1280 by 720 (A2's record) |
| AU-25 | Adopt: critical actions reachable on small laptops without shrinking the photograph needlessly or costing precision                                                                                                                            | A3      | done                                           |
| AU-26 | Adopt: progress where she is looking; no intrusive automatic scrolling                                                                                                                                                                         | A3      | done                                           |
| AU-27 | Adopt, keeping discoverability, recovery and the saving safeguards                                                                                                                                                                             | A3      | done                                           |
| AU-40 | Adopt where justified: list alignment, Trash discoverability, copying an email address                                                                                                                                                         | A2      | done                                           |
| AU-50 | Adopt: a way around Site settings; the two saving behaviours told apart; the existing public theme picker is the way to try a look before choosing the site's default. No separate preview platform                                            | A3      | done                                           |
| AU-51 | Adopt: one clear presentation of what publishing needs                                                                                                                                                                                         | A3      | done                                           |

### D. Public interface

| ID           | Owner's disposition                                                                                                                                                                                                                                                                                          | Package | State                                               |
| ------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------- | --------------------------------------------------- |
| AU-12        | Adopt: the navigation never wraps; the existing responsive menu where the row does not fit                                                                                                                                                                                                                   | B3      | done                                                |
| AU-13        | Adopt, keeping the approved designs: the blue hour theme indicator, the current navigation item's contrast, the loading line                                                                                                                                                                                 | B3      | done                                                |
| AU-19        | Adopt: related pieces that are not always the same first few. Same presentation                                                                                                                                                                                                                              | B3      | done                                                |
| AU-20        | Adopt: an enlarged photograph opens centred. Whole-image viewing and zoom unchanged                                                                                                                                                                                                                          | B3      | done                                                |
| AU-21        | Adopt                                                                                                                                                                                                                                                                                                        | B3      | done                                                |
| AU-22        | Adopt: line-breaking only; the words stay                                                                                                                                                                                                                                                                    | B3      | done                                                |
| AU-23        | Adopt, understated                                                                                                                                                                                                                                                                                           | B3      | done                                                |
| AU-36        | Adopt: an understated "By request" on the applicable series. No badge, no repeated label. The commerce content stays outside the shared exhibition tile                                                                                                                                                      | B4      | done                                                |
| AU-37, AU-54 | Adopt for focus indicators that are really deficient, and forced colours. The navigation rail, tile dots and theme picker look as approved in pointer use; extra focus styling is for keyboard use                                                                                                           | B3      | done                                                |
| AU-38        | Adopt                                                                                                                                                                                                                                                                                                        | B3      | done                                                |
| AU-41        | Explore, conditional on simplicity and quality: see section 3                                                                                                                                                                                                                                                | B4      | done; the threshold is one row, for the owner's eye |
| AU-42        | **Not adopted yet.** A comparison for the owner's eye only: see section 4                                                                                                                                                                                                                                    | B5      | comparison ready for the owner; nothing adopted     |
| AU-43        | Adopt: a "Made to order" Site setting like the one for commissions. On with public series: as today. On with none: a restrained empty state for a direct visitor and no menu link. Off: no link, the unavailable route. Publication and sitemap coherent. A small empty-state part only if it has real users | B4      | done                                                |
| AU-44        | Adopt: gallery and made to order may differ. The gallery favours two columns where there is room and one where that is more comfortable; made to order may be one column on phones. No truncated titles                                                                                                      | B4      | done                                                |
| AU-45        | Adopt: a maximum measure for artwork and series pages on very wide screens only                                                                                                                                                                                                                              | B3      | done                                                |
| AU-46        | Adopt the local corrections (duplicated captions, spacing, alignment). No meaningful metadata removed                                                                                                                                                                                                        | B3      | done                                                |
| AU-47        | By authored thumbnails and catalog preparation; no redesign and no collection-cover management. **No code**                                                                                                                                                                                                  | —       | content                                             |
| AU-49        | Adopt: the cart reachable from a narrow header while it holds something, as a compact labelled icon with its count. Hidden when empty                                                                                                                                                                        | B3      | done                                                |

### E. Photograph labels and captions

| ID    | Owner's disposition                                                                                                                                                                                                                                                                                                                                | Package | State |
| ----- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------- | ----- |
| AU-17 | A private working label is distinguished from an optional public caption (`D-241`). Existing labels are kept and stay private; none is promoted to a caption. Only a caption she writes is shown to visitors. Labels leave public props and metadata. Additive migration if a field is needed. Catalog preparation itself is a separate workstream | A4      | done  |

### F. Compatibility and technical polish

| ID           | Owner's disposition                                                                                                                            | Package | State                                       |
| ------------ | ---------------------------------------------------------------------------------------------------------------------------------------------- | ------- | ------------------------------------------- |
| AU-32        | Verify on the compiled application; improve if it helps. No duplicate requests, no scenery preloaded that is not needed                        | B5      | dropped: measured, no benefit (B5's record) |
| AU-33        | Adopt, ultrawide included, with quality kept for dense displays                                                                                | B4      | done                                        |
| AU-34        | Adopt after checking real consumers                                                                                                            | A5      | done                                        |
| AU-35        | Adopt, without uncontrolled or aggressive prefetching                                                                                          | B4      | done                                        |
| AU-39        | Adopt the meaningful corrections. "Featured on homepage" and the voice stay                                                                    | C1      | done; four wording questions left open      |
| AU-52        | Adopt: restrained email branding and reply-address safeguards. No decorative complexity, no new dependency                                     | A5      | done                                        |
| AU-55        | No broad rewrite. Only real ambiguity about who is responsible and what state a customer is in                                                 | C1      | done                                        |
| AU-57        | Remove proven dead code selectively, after confirming it is no consumer, documented extension point or purposeful infrastructure               | A5      | done                                        |
| AU-58        | Consolidate where it serves approved work. No refactoring for its own sake                                                                     | A5      | done                                        |
| AU-59        | Consolidate or document the timing values. No visible change                                                                                   | A5      | done                                        |
| AU-60, AU-61 | Documents, heading structure and mechanical wording brought in step with the final implementation                                              | C1      | done                                        |
| —            | A focused assessment of the frontend's dependence on modern browser features, with native progressive enhancement and fallbacks: see section 5 | C2      | done: `docs/browser-support.md`             |

### G. Deferred by the owner

Not built in this milestone. The findings and their reasons stay in the
audit for later.

| ID           | What                                                                       |
| ------------ | -------------------------------------------------------------------------- |
| AU-15        | Payment return and confirmation states: with payment-provider verification |
| AU-62        | The alternative two-series composition                                     |
| AU-63        | Filter labels, pending usability observation                               |
| AU-64 (rest) | Decorative waiting effects                                                 |
| AU-65        | The Studio order list on a phone                                           |
| AU-66        | Blur optimisation without evidence from representative hardware            |
| AU-67        | Further scenery asset variants                                             |
| AU-68        | Splitting the large Studio screens                                         |
| AU-69        | Auction functionality or speculative exhibition abstractions               |

## 3. AU-41: adaptive exhibition scenery

This replaces the audit's page-measurement design (its section 7.3 to
7.5). The stacking of two paintings is a problem of short exhibition pages
with a handful of items, so the exhibition decides, from what it shows.

- An optional capability of the shared exhibition composition, driven by
  the count of items it displays. Start at about six and adjust by eye.
- The consuming page may change the threshold or turn the behaviour off.
- Breakpoints are accounted for in CSS where practical.
- It follows the displayed set as that changes (filtering, more pieces).
- The state is a semantic class or data attribute on an existing layout
  element.
- No global height measurement, no extra observers, no hidden probes, no
  new event listeners.
- A page with no header scenery keeps its configured footer scenery
  whatever its length. The quiet and shoreline treatments stay. The
  footer's functional content is always there.

**Animation.** When a change in the exhibition changes the footer's
presentation, its bar must not jump. Preferred: a graceful slide with the
scenery fading. Acceptable if that costs too much: the bar fades out and
in at its new place. Keyboard focus kept; reduced motion respected; rapid
changes handled; no animation on first render; no scroll jump or flicker.
No new animation or layout system.

**Conditional.** If no elegant solution appears that leaves the present
experience and architecture intact, the steward recommends dropping it.

## 4. AU-42: a comparison, not a change

The present phone and tablet featured panel stays the default until the
owner approves otherwise. To be prepared for his eye:

- The existing arrangement beside an alternative with the picker above the
  photograph and content-driven or smoothly adaptive panel dimensions.
- Desktop untouched.
- Portrait, landscape, square and unusually wide examples; mixed sets;
  short and long descriptions; representative phone and tablet widths.
- Assessed for: picker and photograph seen together; empty space; panel
  movement on change; steadiness of the controls; perceived animation
  quality; reduced motion; reading and keyboard order.
- An isolated, development-only prototype that changes no catalog content
  and leaves no permanent experimental machinery.

## 5. Work packages and order

Two lanes run side by side on the one working tree, each a sequence of
bounded packages delegated to a subagent and reviewed by the steward. The
lanes were drawn so that packages running together touch different files.

| Lane A                                                       | Lane B                                                                   |
| ------------------------------------------------------------ | ------------------------------------------------------------------------ |
| **A1** Reliability: AU-02, 03, 14, 16, 56, 64 (part)         | **B1** Buying: AU-01, 28, 29, 30, 31 (buttons), 48, 53 (a, c)            |
| **A2** Studio shell: AU-06, 07, 10, 18, 24, 31 (dialogs), 40 | **B2** Studio orders and requests: AU-04, 05, 11, 53 (b)                 |
| **A3** Studio editors: AU-08, 09, 25, 26, 27, 50, 51         | **B3** Public chrome and pages: AU-12, 13, 19–23, 37, 38, 45, 46, 49, 54 |
| **A4** Labels and captions: AU-17                            | **B4** Exhibition: AU-33, 35, 36, 41, 43, 44                             |
| **A5** Technical: AU-34, 52, 57, 58, 59                      | **B5** AU-32; the AU-42 comparison                                       |

Then, with both lanes finished:

- **C1** Words and documents: AU-39, 55, 60, 61.
- **C2** The compatibility assessment and any fallbacks it shows to be
  needed; a look again at the WebKit upload limitation and the browser
  tests' reliability.
- **C3** Guide screenshots retaken; `make ci`, the whole `make e2e` and
  `make e2e-browsers`; documents; the handback.

**Checks during a package** are focused: the PHP tests and browser specs
that cover what changed, the type-checker, the formatter and linter, and a
look in the headless browser for interface work, in more than one theme
and at a phone and a desktop width. A recommendation that changes
behaviour gets a test that would have failed before. No meaningful
assertion is weakened to fit a change; a test definition changes only
where the approved behaviour changed, and the change is listed.

**Checks at the end** are the whole of C3. What automated checks cannot
show (real devices, real Safari and Firefox, a screen reader, the payment
provider) is said separately.

**Shared test machinery.** The PHP tests share one test database and the
browser tests one test instance, so only one test run may go at a time.
Every `make test`, `make ci`, `make e2e…` and `artisan test` is run under
one lock (`flock`) kept outside the repository.

## 6. Boundaries

The steward decides ordinary local matters and records them. Back to the
owner before acting:

- anything that materially changes an established composition or an
  approved interaction;
- significant architecture, storage or dependency changes;
- transactional semantics or security safeguards;
- a recommendation whose benefit does not appear, or whose regression risk
  turns out larger than expected.

The development database, storage, artwork, manual edits and the
provisional featured descriptions are preserved. The only changes to the
development database are additive migrations. Test fixtures stay on the
isolated test database and instance. Nothing is pushed, merged or deployed;
no live payment credentials; no hosting changes; no new feature scope.

## 7. Record of the work

Filled in as packages finish: what was built, what was checked and how,
what was decided on the way, and what was dropped or left.

### B1, buying (`6215fa7` to `f7c2be6`)

- **AU-01, done.** While a quantity or a note differs from what the cart
  holds, "Check out" is disabled and a sentence beneath it names each
  unsaved field and the button that saves it. Nothing is submitted on her
  behalf. Saving one field keeps what she typed in the others.
- **AU-28, done.** Each quantity field says whether it is saved; "Save
  note" is live only when the note differs; a print's field takes its real
  ceiling, and the server refuses a number above what is left with its
  reason (before, it accepted the number and blocked checkout afterwards);
  a refused number goes back to the cart's number with the reason tied to
  the field; a sold-out print line offers only "Remove".
- **AU-29, done in part.** "Something not right? Write to Cornelia." on
  every order state; the country by name; a sentence about the
  confirmation email only when `order_emails` records it as sent, so it is
  usually absent on the very first view of the paid page and present
  afterwards. **Not built: a link back to the quote.** The site keeps a
  quote's address only as a hash, and remembering it would go against the
  safeguard the order page's tests enforce; the page says how long the
  quote stays open and that the link in her email leads back.
- **AU-30, done.** "See that order" is a 44 px button; "Cancel that order"
  asks first, as the order page does; after a lapsed payment the notice
  names the wait where checkout would refuse.
- **AU-31, done for buying buttons.** A `BusyLabel` that keeps a button's
  width, on every buying button.
- **AU-48, done.** The price has its own right-hand column in cart and
  order lines; one title treatment. `D-190` is untouched except that the
  empty picture column is dropped when no line in an order has a picture.
- **AU-53 (a), done.** With the shop off a series page heads its chips
  "Styles" and offers "Ask about this series" (the contact page).
  **(c), done conditionally.** Only under the `gateway` tax strategy does
  the cart say "Total before tax"; nothing changes under `none`.
- Checked: 190 PHP tests in 12 files; 45 browser tests on the desktop shop
  project and 16 on the phone one; the shop-off teardown in five themes;
  49 screenshots in three themes at 360 to 1366 px. Not run in this
  package: the tablet shop project, Firefox, WebKit.
- Test definitions changed with the behaviour: the country's name; the
  wait-aware notice; cancelling from the cart now needs "Yes, cancel it";
  the print-quantity refusal and the note's status are read at their own
  places. New: `shop-cart-edits.spec.ts` and five PHP tests.

### B2, Studio orders and requests (`8cfe1ba`, `39d07fc`)

- **AU-04, done.** On the Studio's order and request pages the answer to
  an action is drawn in the part of the page whose button was pressed,
  takes keyboard focus, and scrolls only if it is not already wholly in
  view. Where the form she pressed in has gone, the answer lands in what
  took its place. A refused field takes focus instead. The shared part is
  `hooks/use-action-answer.ts`.
- **AU-05, done.** A quiet "Total the buyer pays" under Price and
  Shipping; the send dialog reads back the title and "price + shipping =
  total". An amount the server would refuse gives no total and the dialog
  says so. No value threshold.
- **AU-11, done.** "This will not be sent" and "Put this back on sale"
  name the exact item ("(Print, A4)") in the question, the answer and the
  history, and the amount to refund, worked out on the server.
- **AU-53 (b), done.** While an unpaid order's amount or currency does not
  add up, "Cancel this order…" is replaced by a sentence saying why. The
  server's refusal is unchanged. Other attention reasons still offer
  Cancel, because it can succeed there.
- Checked: 105 PHP tests in six files; `shop-orders` and `shop-requests`
  on the desktop and phone shop projects (28 passed; one intermittent
  failure in a B1 test, since corrected at `df9769a`); looked at in the Studio's light
  appearance at 1366×768 and on a phone. Not seen rendered: the
  "already covered by a refund" variants, the Studio's dark appearance.
- Test definitions changed with the behaviour: three `StudioOrdersTest`
  sentences that now name the item and the amount.
- For later: the guide's pictures of the order and request pages predate
  these changes (C3).

### A1, reliability (`40f8f77` to `d52fbf0`)

- **AU-02, done** (fulfils `D-163`). Three presentations:
    1. A notice over the page she is on, for any visit or form that gets no
       page back (server failure, the site away, no connection, an old form
       token, too many tries, a refusal). Its words separate "that may not
       have gone through" from "that was not sent". A page that was asked
       for gets "Try again"; **something that was sent is never sent again
       by the notice**, and what was typed stays. It sits at the foot of
       the window on the public site and at the top in the Studio.
    2. A boundary inside each layout: a page that fails while drawing, or
       whose script cannot be fetched, is replaced inside the public header
       and footer, the Studio's menu or the sign-in frame, in the manner of
       the not-found page. A last boundary stands round the whole
       application.
    3. Server pages: a page in the Studio's or the sign-in frame for a
       Studio address that is refused, missing or asked for too often; and
       plain themed pages for 500, 503, 419, 429, 403 and 404 that need no
       script, session or database (`resources/views/errors`,
       `App\Http\ProblemPages`).
       Two things beyond the audit's note. A Studio form sent after she has
       been signed out is answered "signed out" with a notice offering sign-in
       in a new tab, where before the sign-in page replaced her page and her
       typing. And a refusal for an old form token carries the present
       session's token cookie, so "send it again" works; the check itself is
       unchanged.
- **AU-03, done.** A gallery batch that fails is asked for once, said
  beside "More pieces", and tried again only when she chooses the link
  (48 requests in three seconds before; one now). A save refused with a
  status the queue does not name is not sent again by itself: it goes on a
  change, "Try now" or "Save changes" (six sends in four seconds before;
  one now).
- **AU-14, done.** "Earlier pieces" only when pieces are shown.
- **AU-16, done.** The gap was real: pieces are matched by slug, so a later
  batch can give a tile fewer photographs than the one it is showing. The
  tile reads nothing past the end and goes back to its first. No redesign.
- **AU-56, done.** The tree's shape is decided when a page arrives, not at
  hydration. Checked on the development site, where pages are rendered on
  the server: no hydration message with or without reduced motion, and the
  warning returns with the fix reversed. The test instance does not render
  on the server, so no automated test guards this.
- **AU-64 (functional), done.** With something typed in the page, a failed
  change of look no longer reloads; a notice says so.
- Checked: 982 PHP tests (Access, Auth, Security, Studio, Site and the new
  `ProblemPagesTest`); 177 public and 161 Studio browser tests on the
  desktop and phone projects (one existing theme-picker scroll assertion
  failed once and passed 4 of 4 on repeat); about 80 screenshots in four
  themes and both Studio appearances. No existing assertion was changed.
- Not verified: the notice while a dialog is open (it may close the
  dialog, or be hidden from assistive technology); the plain 500 and 503
  pages in a browser (they share the 404's layout, which was seen); a real
  expired token in a current browser, which Laravel 13 lets through by the
  request's origin, so the handling was tested with a forced answer.
- Left as it is: a stale password confirmation on the People pages still
  takes an Inertia form to the confirm-password page.

- Afterwards (`3e47220`): one of this package's tests failed once in a
  repeat run, and the cause was real. A refusal that arrived while the
  confirmation dialog was still closing put focus on the refused field too
  early, and the closing dialog took it back. Both paths of the hook now
  wait for the dialog to leave. The test forces the race: it fails with
  the old hook and passed 8 of 8 with the new one.

### B3a, public chrome and home (`2f22c9b` to `3597850`)

- **AU-12, done.** The row of links shows only where it fits on one line
  beside the signature; below that the existing menu takes over. The
  breakpoint is chosen from the links' words (`navRowFrom` in
  `site-nav.tsx`), by an estimate and not by measuring; it always leaves
  room for the cart link, so the header does not rearrange when something
  is added. With the site's full set of links the row starts at 1024 px,
  so **an upright tablet now gets the menu button**; a short set keeps the
  row from 768.
- **AU-49, done.** While the cart holds something a narrow header shows a
  bag icon and the count beside the menu button, named "Cart, 2 items", 44
  px. Absent when the cart is empty. The menu keeps "Cart (2)".
- **AU-13, done.** In the dark scheme only, the theme dot's rim is drawn
  at `foreground/70` (all five dots of the open pill, not only the closed
  one). The dark aura under the current link is eased from 46%/18% to
  32%/14%: its worst contrast goes from 4.08:1 to 4.75:1, measured from
  pixels on the solid header. The page-load line is drawn in `--primary`,
  which removes the colour literal in `app.tsx`.
- **AU-22, done.** One line with bullets where the whole tagline fits,
  otherwise one phrase to a line without bullets, decided in CSS from the
  container's width (`PhraseLine`). Words unchanged. Between 768 and about
  800 px it stacks in every theme, including two where one line would just
  fit, because the estimate uses the widest theme's type.
- **AU-23, done.** "Front" and "Reverse" under each photograph when both
  show.
- **AU-37 (public), done.** The site's ring on the commissions radios; the
  tile dots' keyboard focus ringed in the dot's own black on its light
  disc. Pointer appearance unchanged.
- **AU-38, done.** `overflow-wrap: anywhere` on public headings and the
  breadcrumb; 266 heading measurements on 13 pages were the same with the
  rule on and off.
- **AU-54, done.** Navigation links show the standard ring on keyboard
  focus as well as the rail. In forced colours the swatches keep their
  colours, the chosen one is outlined and every button has an edge.
- Checked: 337 browser tests on five projects (two unrelated failures of
  its own scaffolding aside, one existing theme-picker scroll assertion
  failed once under load and passed on rerun, the second time this has
  been seen); the buying specs on the desktop and phone shop projects; 57
  PHP tests. Looked at from 320 to 1366 px in morning mist and blue hour,
  and in forced colours. Not measured: the current link's contrast over
  scenery (the overlay header).
- Test definitions changed with the behaviour: a focused navigation link
  now expects the ring (it was asserted to have none); "Cart (n)" is read
  from the row link now that a narrow header holds a second cart link; the
  cart link's props include `count`.
- The estimates behind the navigation breakpoint and the tagline's fit are
  calibrated on today's five theme typefaces (`LETTER` in `site-nav.tsx`,
  `EM_PER_CHARACTER` in `phrase-line.tsx`); a much wider face would want
  them revisited.

### A2, Studio shell, focus and notifications (`3cbf15a` to `965449a`)

- **AU-06, done.** Toasts are body size, stay eight seconds, are up to
  32rem wide and sit under a dialog's veil, dimmed, never on top of it.
  They sit low where there is no bottom bar and above the bar where there
  is one. The undo message is stacked: the sentence on its own line, Undo
  and Close beneath.
- **AU-07, done.** Scroll padding on the Studio's root keeps a focused
  control clear of the save bar and the phone header. A dialog hands focus
  back to what opened it, or to the nearest surviving part of the page
  (`hooks/use-return-focus.ts`, in `Dialog` and `DecisionDialog`, so the
  confirmations, the thumbnail editor and the picture dialogs have it).
  The phone menu opens with focus on the sheet.
- **AU-10, done.** The administrator's and the editor's sentences say what
  each role reaches, following `UserRole::permissions()`: an administrator
  "also messages, orders and requests, with buyers' names, addresses and
  email addresses"; an editor "no messages, orders or buyers' details".
- **AU-18, done.** No positive tab indexes: Email, Password, Show
  password, Forgot your password?, Sign in. The eye is a tab stop with a
  pressed state. The card is the page's `main`. The arrival message is a
  bordered status above the form. Sign-in security untouched.
- **AU-24, done.** The sidebar's foot is pinned and only the menu scrolls;
  on a short wide window the rows tighten so the whole menu shows at
  1366×768. "View the site" opens in a new tab. On a phone the menu
  scrolls as one sheet (pinning the foot there hid "Activity").
- **AU-31 (dialogs), done** for trash, take off the site and hide in the
  artwork and series editors, the People actions and cancelling an
  invitation: the confirmation stays open, busy and undismissable until
  answered. The order and request pages' confirmations followed in a B2
  follow-up.
- **AU-37 (Studio), done.** A full-strength outline on Studio radios and
  tick boxes and on the rich-text frame.
- **AU-40, done.** A row's text takes the remaining width, so the status
  label has one place; "Trash (n pieces)" under the Artwork list; "Copy
  the email address" on Messages.
- Checked: 46 PHP tests; 19 Studio specs on the desktop and phone projects
  (194 passed; three of its own corrected; one failure traced to A1's
  notice, below); the order and request specs after the dialog changes (17
  passed); `public-contact` (20). Looked at in light and dark at 390 and
  1366×768.
- Test definition changed with the behaviour: "View the site" is asserted
  to open a new tab.
- Found: A1's problem notice at the top of the Studio covered the "All
  pieces" link in one existing test (`artwork.spec.ts`, "photos chosen for
  a start that did not get through…"). Returned to A1.
- Not verified: a screen reader on the waiting dialog; browsers without
  `:has()` fall back to the tall toast offset and no bottom scroll padding.

### B3b, artwork and series pages, tiles (`67bdd71` to `79f035b`)

- **AU-19, done.** Related pieces are the next four after this one in the
  gallery's own order within its collection, wrapping at the end; never
  the piece itself, none twice; a small collection shows the others it
  has. Heading and cards unchanged. Two reads, not one: the gallery's
  order has six parts with nulls, so "after this one" is not a safe single
  comparison.
- **AU-20, done.** The full-size dialog opens scrolled to the middle on
  both axes, without animation, once per opening. The title may wrap. Fit,
  sizes and zoom levels untouched.
- **AU-21, done.** On a single-photograph tile a pointer that goes down on
  the picture and travels sideways more than 10 px does not follow the
  link. A click, a tap, the keyboard and a small wobble still open the
  piece. A drag that starts on the title still clicks, as on the other
  tiles. Answers the question left open in `docs/motion.md`.
- **AU-45, done.** Breadcrumb, article and related strip are held to the
  header's measure (`page-measure.ts`). Element boxes are identical before
  and after at 1366, 1440, 1680 and 1800; the change begins at about 1824
  px. At 1920, 2560 and 3440 the breadcrumb starts under the signature.
- **AU-46, done in three parts** (the caption point belongs to `AU-17`).
  From `md` the four related cards share rows, so pictures and titles are
  level when one title wraps (CSS subgrid; without it each card is
  top-aligned as before). On a phone four view thumbnails share one line.
  The empty answer box under the buying buttons takes no room, so the band
  between "Buy a print" and the details is 24 px, not 72 (`:has()`;
  without it 48 px). The "Collection" row stays.
- Checked: the related-pieces PHP tests; `public-artwork` and
  `public-tile-photos` on the desktop, tablet and phone public projects
  (82 and 50 passed, none failed). Looked at on the development site, read
  only, from 320 to 3440 px. No existing assertion changed.
- Not verified: the single-tile drag with a real finger; the series page's
  measure has no browser test (the samples have no series); browsers
  without subgrid or `:has()`.

### A1 afterwards (`274e3b5`)

The Studio's problem notice, first placed at the top of the window,
covered the "All pieces" link in an existing test and so in life. It now
sits at the foot on both sites, lifted clear of an editor's save bar,
above toasts and under an open dialog. The wizard's failed start says
nothing on the page itself, so the notice was kept, not removed. Its
second sentence became "Anything you typed is still here", true also where
nothing was typed. No "dismiss the notice" step was added to any test.

### B5, the featured panel comparison (`79a3893`) — AU-42, for the owner's eye

**Nothing on the site uses the alternative.** The home page is unchanged.

- The comparison is a development-only page,
  `/styleguide/featured-comparison` (404 in production, by test). A strip
  at its head switches the set of pieces (all upright, all lying, mixed,
  mixed with a panorama) and what is shown (A as today, B, or both);
  `?theme=` works as on the other styleguide pages. Placeholder pieces
  only.
- B is a `narrow="adaptive"` variant of the real `FeaturedPieces`, default
  `fixed`, passed only by the comparison page. Below 1024 px: the picker
  under "Featured", then the picture, then the shown piece's words; the
  stage follows the shown piece, never flatter than 4:3 nor taller than
  today's, with one 420 ms eased change of height. From 1024 px B's boxes
  equal A's (measured).
- Measured at 360, 390, 430, 768 and 834 px (the full table is beside the
  screenshots in `storage/app/design-audit/2026-12/refinement/B5/au42/`):

    |                                         | A, today          | B, picker above                                   |
    | --------------------------------------- | ----------------- | ------------------------------------------------- |
    | Picker and picture together, phones     | 682 to 934 px     | 235 to 565 px                                     |
    | Cases taller than the screen            | 12 of 40          | none                                              |
    | Empty stage above and below the picture | up to 183 px each | none down to 4:3; bands remain for a 3:1 panorama |
    | Picker moves on a change                | no                | no                                                |
    | Words move on a change                  | no                | up to 219 px                                      |
    | What follows the panel moves            | no                | up to 430 px                                      |

- The steward's reading against the owner's seven criteria: B is clearly
  better for seeing picker and photograph together and for empty space;
  equal for the steadiness of the controls and under reduced motion (the
  height changes in one step); **worse for movement** (the words and
  everything below the panel move) and less calm in animation (a tall
  picture is briefly clipped by the moving edge while the pictures
  cross-fade). Reading order on a phone is better in B, but the picker
  then comes before the "Featured" label in the page, and at desktop
  width B's Tab order differs from A's though the two look the same: an
  adopted version would have to settle both.
- If the experiment is dropped, these go together: the `narrow` prop,
  `styleguide-featured.tsx`, its controller action and route, its two
  tests, `painting-panorama.svg`, and the notes in `docs/components.md`
  and `docs/development.md`.
- Not seen on a real phone, in Safari or Firefox, or with a screen reader.

### A3, Studio editors (`b070769` to `2f5b7b2`)

- **AU-08, reproduced, then done.** With the fix switched off, three new
  tests (a piece, a page and a series on the site) each failed with the
  status still "failed" after the old title was typed back. Cause: on
  something on the site, typing only republishes values, and the queue
  looked at a refusal again only when it next sent something. Now the
  whole refusal goes when the values equal what is stored, and each
  field's message goes when that field is no longer what was refused. An
  editor's red headline goes with the last line of its list.
- **AU-09, done.** Pages ask before "Take off the site" and "Move to
  trash" and wait for the server; "Put on the site" says the page is
  there; a page on the site has "View on site". In the thumbnail editor,
  after a change, Escape and the cross ask "Discard your changes to the
  thumbnail?" in place of the buttons, with focus on "Keep editing"; an
  outside press still does nothing; with no change they close as before.
  "Remove thumbnail" acts at once and offers "Put it back": the thumbnail
  is a form value, so putting it back is exact. The unsent quote's
  "Discard this draft" followed in a B2 follow-up.
- **AU-25, done.** The dialog no longer grows past the screen; its header
  and footer stay put and only the body scrolls. At 1366×768 and 1280×720
  the photograph, the preview, Shape, Mask and the three buttons are in
  view together, and choosing Oval moves nothing. The four number fields
  are one press away, behind "Exact position and size". The photograph
  keeps its size (585×390 at 1366×768); the preview is the part that
  became smaller on a small laptop (about 161 px, from about 307). Crop,
  handles, keyboard steps and numbers are unchanged.
- **AU-26, done.** The drop zone says "Sending 2 of 5…", then "5 photos
  added below." and how many were not added. No scrolling. One polite live
  region, announcing the start and the end; the running count is visual.
- **AU-27, done.** On a phone the bar shows only the status while every
  button in it is disabled, and two buttons share a row when there is a
  change (72 px quiet, 140 px with a change, at 390 wide). "Not saved yet.
  Your changes aren't on the site until you save them." What the buttons
  do, "Try now" and the leave-page guard are unchanged.
- **AU-50, done.** Two rows of jump links, headed "Saved with “Save
  changes”" and "Saved at once"; a rule and a sentence before Collections;
  the button reads "Save changes"; and a sentence with a new-tab link:
  open the site and press the coloured dot at the foot of any page, which
  changes the look for her alone. No preview machinery.
- **AU-51, done.** A refused "Put on the site" turns the "Before it can go
  on the site" box into the alert, with the refusal's words and any line
  the list lacked; no second list; on "Check and finish" the box sits
  above the piece while anything is missing. Pieces and series alike.
- Checked: the new `studio-editors.spec.ts` and nine Studio specs on the
  desktop and phone projects (119 passed), six on all three sizes (93
  passed), `artwork-thumbnail` on desktop and phone (20), two shop specs
  (7). Looked at in light and dark at 390 and 1366×768, the thumbnail
  editor also at 1280×720, 1440×900 and 1920×1080.
- Test definitions changed with the behaviour: two page tests confirm in
  the dialog before the page goes to the trash; the thumbnail test opens
  "Exact position and size" before filling the numbers; the refused
  publish of a series is read in the one list; "Not saved yet. Trying
  again…" has its full stop; the Site settings button is "Save changes".
- Not run: the guide's screenshot spec (two wordings changed in it).

### B5, the hero preload (`1bc69d8`, taken out again in `a1223a3`) — AU-32, verified, not adopted

The owner asked for it to be verified on the compiled application and
improved "if beneficial". It was built, measured, and removed.

Compiled application, 1.6 Mbps with 150 ms latency, home and gallery,
three themes, two runs each; means in seconds, home / gallery:

| Variant                         | Hero request starts | Last script | First contentful paint | The hero on screen |
| ------------------------------- | ------------------- | ----------- | ---------------------- | ------------------ |
| No preload                      | 5.37 / 5.55         | 6.66 / 6.84 | 5.43 / 5.62            | 8.71 / 8.89        |
| Preload, default priority       | 0.17 / 0.14         | 7.54 / 7.61 | 6.41 / 6.43            | 7.66 / 7.96        |
| Preload, `fetchpriority="high"` | 0.20 / 0.15         | 7.56 / 7.61 | 6.43 / 6.43            | 7.66 / 7.97        |

Run-to-run noise was about 0.05 s. Either preload shows the painting
about a second sooner and the page's first words about a second later,
because on the host a page is drawn in the browser and the painting
shares the line with the scripts. A second more of blank page for a
painting that fills in a second sooner is not an improvement, so there is
no preload. A test now holds what was confirmed on the way: a page asks
for the hero once, only if it draws it, in the visitor's theme
(`site-scenery-requests.spec.ts`). Not testable here: a host with HTTP/2
prioritisation might treat the default-priority preload more kindly;
`1bc69d8` holds the complete preload if that is ever shown.

### B4a, exhibition (`b9e5332` to `3e710a7`, stylesheet in `b551c60`)

- **AU-33, done.** The grid's `sizes` stop growing at the tile's real
  width from a 1552 px window; the home page's collection cards and the
  two faces of "Turn it over" state the widths they are laid out at.
  Tested at 1920 and 2560 and at pixel densities 2 and 3.
- **AU-35, done.** The next batch is asked for a window and a half ahead,
  between 600 and 1800 px, read when the watch is set and after each
  batch; no resize listener. Only ever the next batch; A1's failed-batch
  rule untouched.
- **AU-44, done.** Gallery: two columns from a 358 px window (so 360, 375,
  390 and 414 have two), one at 320; where two tiles share a phone's
  width the titles step down to 16 px (a new `--text-h5` token), never
  truncated. Made to order: one column on phones, two from about 506 px.
  `sizes` follows the columns. Refines `D-045`.
- **AU-36, done.** The server sends `byRequest` on a series card only
  while the shop is on and the series is not bought directly; the price
  line then reads "From $30 · by request" in the quiet colour, or "Price
  by request" with no price. Nothing more for a series bought directly,
  nothing with the shop off. The shared tile knows none of it.
- **AU-41, done: it came out simple, so it was kept.** `ExhibitionPage`
  takes the count of what it shows and `sparseUpTo` (how many make one row
  on a phone, a tablet and a desktop; `false` switches it off) and marks
  its root `data-exhibition-sparse`. One CSS variant (`:root:has()`) lets
  the footer put its painting away and shrink to its links, theme dot and
  copyright line. No measuring, no observer, no listener. After a change
  of filter the footer's height and the painting's opacity ease over the
  slow duration token (420 ms); a page that arrives is already in place.
  Nothing in the footer is unmounted, so focus stays. Reduced motion is
  covered by the existing global rule. A browser without `:has()` keeps
  the painting.
    - **The threshold became one row, not six.** Measured with the
      painting kept at 390, 768, 1366 and 1920 in two themes: with a row
      or less the two paintings sat within a tenth of a window of each
      other; with two rows the page read as one page with two paintings.
      So the gallery's marks are 2 / 2 / 3 items (phone / tablet /
      desktop) and made to order's 1 / 2 / 3.
    - Two borderline cases keep the painting: four to six pieces at 1920
      (a gap of 0.12 to 0.24 of the window) and three or four on a phone.
      The owner should look at the pictures before the rule is called
      settled: `storage/app/design-audit/2026-12/refinement/B4a/au41/`.
- Checked: `MadeToOrderTest` and `ShopOffTest` (23); the gallery, home and
  footer specs on the three public projects (the footer spec 41 passed
  after two corrections of its own); the new series-list spec (5). Looked
  at against the development site, read only, with 0 to 12 pieces at four
  widths in two themes. No existing assertion changed.
- Not verified: the transition was confirmed by its events and timings,
  not watched as frames; Chromium only; `sparseUpTo={false}` has no user.
- Seen on the way, outside the package: between 1024 and 1124 px "Turn it
  over" shows one face, because its columns are narrower than 28rem there.

### A5a, emails, the public shell, timings (`b83c0b5`, `44f0309`, `3d84114`, `cd1e452`)

- **AU-34, done.** No public controller flashes a toast and no public or
  sign-in page calls one, so the toast host left the application's root:
  it is mounted in the Studio's frame, the account set-up frame and the
  sign-in frame. Public pages no longer carry the "Notifications"
  landmark. The `appearance` cookie was written in the browser at start;
  that write is skipped on themed pages. The Studio's light and dark
  preference works as before.
- **AU-52, done.** Every email goes through one frame, so buyers' and the
  Studio's own emails wear the same dress: her name at the head, linked to
  the site; the default theme's paper, card, ink, border, button and link
  colours; her name, the site's address and the contact email (when set)
  at the foot. No image, no new package, no "All rights reserved". No
  email's wording changed. The colours live in one class,
  `App\Notifications\MailDress`, each beside the token it copies, because
  email cannot use the stylesheet's variables; a test compares it with the
  default theme's file. **The reply address:** nothing transactional
  changed. With no contact email a buyer's email is sent without a
  Reply-To, as before (now tested), and the Studio's Home says under
  "Needs your attention" that the site has no contact email while the shop
  or commissions are on, with a link to Site settings.
- **AU-59, done.** The theme change's 320 ms is the token
  `--motion-duration-theme`. The navigation's spring (220/24) and its six
  durations fit no existing token, and naming them would fill the token
  set with one component's numbers: they are recorded as a deliberate
  exception in `docs/motion.md`, "The navigation's own timings", with
  comments at the code. Nothing visible changed.
- Checked: 119 PHP tests (one failure from AU-43's work in flight, since
  put right there); fourteen browser specs on four projects (258 passed;
  five failures in `public-motion`, all from other packages' work in
  flight, followed up there); new `site-shell`, `site-theme-fade` and
  `shop-home-notice` specs. Eight customer emails rendered as HTML, text
  and pictures at 600 and 360 px in
  `storage/app/design-audit/2026-12/refinement/A5a/emails/`. No existing
  assertion changed.
- Not verified: real mail programs (headless Chromium only).
- For staging: `MAIL_FROM_ADDRESS` defaults to an example address and
  nothing checks it in production; with no contact email a buyer's reply
  goes there. And the buyers' emails still say "reply to this email" when
  there is no contact address.

### A4, labels and captions (`eb6d6b9`, `8897df1`, `eb0bd35`, `126ddc0`) — AU-17

- **Before:** a photograph's label was sent to every public page as
  `label`, used in the fallback alternative text ("Title, Label"), shown
  as the viewer's caption, the thumbnails' names, the zoom's title and the
  tile dots' names, and read by "Turn it over".
- **Schema.** One added nullable column, `photographs.caption` (200
  characters). `label` is untouched; no label was copied into a caption.
- **Public pages.** No public picture carries `label`. `caption` is there
  only when she wrote one. Alternative text falls back to the title, with
  the caption if any, never the label.
- **Viewer.** Under the picture: "caption · view 2 of 3", or "View 2 of
  3" without one, and nothing for a piece's only photograph. The small
  pictures are always "View n" (a sentence-length caption was cut short
  under a thumbnail; it is read out with the thumbnail's name and shown
  whole on the line above). The zoom's title is the piece's title with the
  caption or "view n of m". Tile dots: "Photo n of m" with the caption if
  any. This settles `AU-46`'s caption point.
- **"Turn it over".** The front and the reverse are still found by her
  label, on the server; the two faces are always named "Front" and
  "Reverse", the site's own words.
- **Studio.** Each photograph has "Label, for you only" and, separately,
  "Caption on the site", both optional, each with a hint saying who sees
  it; both go through the same save queue; replacing a photograph keeps
  the caption with its place.
- **The importer** writes labels and never captions, as before.
- **Development database.** The migration was applied with `make migrate`
  after the PHP tests passed. Before and after: 274 photographs, 267 with
  a label, the same SHA-256 over all labels and over all alternative
  text, and no caption.
- Checked: about 340 PHP tests after six old expectations were brought up
  to date; the public artwork, motion and tile specs on desktop and phone
  (102 passed); three Studio specs (45); the made-to-order shop spec (5).
  Looked at in two themes at 1440 and phone width, and one real piece's
  page on the development site, read only.
- Test definitions changed with the behaviour, all for one reason, that a
  label is no longer sent or shown: PHP tests that read `label` from
  public props now find it on the server by the picture's address; the
  viewer's radios are "View 1…"; caption lines and dialog names use the
  caption or the position; dot names lose the label.
- **For the catalog workstream, not done here:** on the development site
  all 267 labelled photographs have alternative text that ends with the
  label's words in brackets ("Photograph of … (alternate view)"),
  composed by the archive importer. Until that content is revised,
  working words still reach visitors through alternative text.
- One commit of this package (`eb6d6b9`) staged a line at a shifted place
  and did not parse; repaired in `8897df1`. Between `481d17f` and
  `eb6d6b9` the branch does not parse either, because one package
  committed a file whole while another's edits were in it. The tip is
  sound; those commits are not points to build from.

### B4b, the Made to order setting (`8c6ea24`, `983cb04`, `61f6fb2`) — AU-43

- **The setting.** `made_to_order_enabled`, on by default, in the existing
  settings table: no migration, nothing applied to the development
  database. In Site settings, "Offer made to order" sits just above "Take
  commission requests" and is saved with "Save changes"; the change is
  written to the activity log.
- **On, with a series on the site:** as before: list, menu and footer
  link, sitemap entries.
- **On, with none on the site:** the list answers with its title and
  introduction, then "Nothing is being made to order just now." and "Go
  to the gallery"; a second link is "Ask for a commission" while
  commissions are on, otherwise "Write to Cornelia" if the contact page
  is published, otherwise none. No menu or footer link; not in the
  sitemap; `noindex`; no canonical address. The footer puts its painting
  away (AU-41), since nothing is shown.
- **Off:** the list, every series' page and the series request form (to
  read and to send) answer the site's themed not-found, the same as any
  address that does not exist. No link, nothing in the sitemap. The
  Studio's Made to order section stays fully usable and says that
  visitors see none of it.
- **What "off" is, in the code:** one gate, in
  `PublicCatalog::seriesQuery()`: while off, no series is public, exactly
  as if each had been taken off the site. Nothing in the cart, checkout,
  order or payment code changed. It follows that a made-to-order line
  already in a visitor's cart when she switches off shows as no longer
  available, as it would if she unpublished that series, and works again
  if she switches back on; an order already at payment keeps its own
  copy; a quote already sent can still be paid (tested). Letting a line
  already in a cart still be bought while off would need a second read
  path through the cart and checkout, a change to transactional code:
  not built, and the owner's to ask for.
- **`ExhibitionEmpty`** (a sentence and up to two links, the words the
  page's) has two users: this list, and the gallery of a site with no
  piece at all, whose "There is nothing in the gallery yet." is now the
  same lead-size sentence. A filtered gallery keeps its status line.
- **Also:** Site settings' jump links leave one pixel above their target;
  with the taller page a heading was clipped by a quarter of a pixel and
  an existing test failed on it. The cause was fixed, not the assertion.
- Checked: 742 PHP tests (the four affected files again on the final
  code, 44); `public-empty` and `site-settings` (29); the shop teardown's
  off and on round trip (2); four shop specs (11); gallery and footer
  specs (54). Looked at: the empty list at 390 and 1366 in two themes
  with one link and with two; the empty gallery; the switch and the
  Studio's list while off, desktop and phone.
- Test definitions changed with the approved behaviour (`D-234`,
  `D-242`): the list with nothing public was "not found" in two
  `MadeToOrderTest` assertions and one `ShopOffTest` address and is now
  an empty answer; `ShopSettingsTest`'s exact shape gains `madeToOrder`.
  `shop.teardown.ts` now signs in through the shared helper and runs its
  two tests one after the other (test infrastructure, in the spirit of
  `D-236`).
- Not verified: tablet width and the other three themes for the empty
  state; the accessibility specs were not run over the new switch (it
  reuses the commissions switch's markup); no guide picture yet.

### A5b, dead code and shared parts (`0faf06f`, `fc9b0e9`) — AU-57, AU-58

- **AU-57, done.** The import scan was done again on the tree as it now
  is and matched the audit's list. Removed, each with no importer (static
  or dynamic) and no mention in PHP, Blade, tests or documents as
  something to build on: two never-imported components
  (`alert-error`, `heading`); five kit parts (`avatar`, `breadcrumb`,
  `icon`, `navigation-menu`, `skeleton`); `use-current-url`; the two
  starter-kit auth layouts and the logo icon only they used; the unused
  hook in `use-two-factor-auth` (its one used constant moved to
  `lib/one-time-code.ts`); the `components/site` barrel (the components
  document now says to import each part from its own file); the scenery's
  `'gallery'` variant and its eight selectors; the chart tokens. No page
  was removed: every page is still rendered by name from PHP.
- **Kept, and why:** `components/ui/alert.tsx` (a general kit part the
  audit did not name, now without a user); the sidebar tokens; the
  `@source` line for pagination views (only a production build can show
  no class is lost); the styleguide pages, the AU-42 comparison page and
  `FeaturedPieces`' `narrow` prop (purposeful). The packages
  `@radix-ui/react-avatar` and `@radix-ui/react-navigation-menu` now have
  no importer; taking them out is a dependency change and is left as a
  recommendation.
- **AU-58, done, within the owner's limit.** `PageFrame` and `PageTitle`
  for the nine public pages that wrote the same frame word for word;
  `Breadcrumb` for the three written out (the series request form's
  quieter colours kept by a prop); the Studio's `Section` shared by the
  order and request screens. Not done: the not-found page (a different
  frame), the Studio's three other `Section` variants, the collections
  and subjects twins, and the audit's scenery custom properties (approved
  scenery, not asked for).
- **No visible change, measured:** boxes, attributes, class sets and 35
  computed styles of the frame, heading, breadcrumb and sections on 40
  page states at 1366 and 390 px, before and after: 38 identical; the
  two that differ are the Studio order screen, by an order number and by
  emails recorded later in the run, as a control run of unchanged code
  also shows.
- Checked: type-check and lint clean; eleven public and Studio specs on
  three projects (225 passed); six shop specs on two (74 passed). No test
  file edited.
- Not verified: Firefox and WebKit; that no utility class was used only
  by the removed files (waits for the production build in the final
  checks).

### C1, words and documents (`b5173be`, `ff5dbb0`, `4ce3fff`) — AU-39, 55, 60, 61

A corrections pass, not a rewrite. A sentence changed only where it was
wrong, named one thing two ways, or was mechanically off.

- **AU-39, corrected:** the quote's email is no longer called an
  "invitation" ("Send the quote's email again"); the order status under
  the "Never paid" tab is "Never paid", not "Not completed"; an order
  that needs attention says on its own page "Read what happened below,
  and follow its steps." (the list keeps "Open it…"); "Not marked as
  paid." where the provider took money and the order is unpaid;
  "Everything else has been sent." when an item was declined; "Go to the
  payment page", "Reply by email", "Change theme", "View on site", "The
  site" (for "The system") each said one way; a page's removed pictures
  say "Restore"; buttons that ask before acting end in "…" ("Take off
  the site…", "Move to trash…", "Hide it…"); three validation sentences
  no longer name columns; the drop zone and the refusal give one figure
  for a photograph's size; several smaller doubled names.
- **AU-39, not adopted:** "Featured on homepage" (kept, as the owner
  said); "the buyer" beside "the person who asked", and the typeface
  names in a look's description (both wait on questions the owner has
  not answered); collections' "Save"; "Invitation expired"; the cart's
  "Update" (B1 rebuilt that editing). "Bring back" stays for collections
  and subjects, because the server's sentences and the activity log say
  it.
- **AU-55:** the Studio's three "We could not confirm…" are "The studio
  could not confirm that was done." The public "we", "Send us a message"
  and the sign-in's "we" are left: no broad rewrite, and who answers is
  the owner's open question.
- **AU-60:** `docs/theming.md`, `docs/adding-pages.md`,
  `docs/development.md`, four guide chapters and several code comments
  say what the site now does (five looks, a theme change in place, the
  type scale to `h5`, reduced motion in the Studio, the "Discard this
  draft…" dialog, "Never paid").
- **AU-61:** typographic apostrophes in fourteen interface strings, the
  photographs' language file and four server sentences; "Loading the
  editor…"; the editors' photograph, thumbnail and prints headings are
  `h3`, where they skipped to `h4`; heading structure read on 22 screens:
  one `h1` and no skipped level, except the development comparison page,
  which now has a hidden `h1`.
- **The made-to-order hint** in Site settings went from six sentences to
  four, keeping its three facts.
- Checked: 711 PHP tests; five focused browser runs (140, 108, 26, 28 and
  20 passed; two failures on the way were test sentences still with a
  straight apostrophe, corrected). Test definitions changed only to
  follow a changed sentence; two assertions were added.
- Not verified: the two new order sentences were asserted in PHP, not
  opened in a browser; the heading check did not reach a cart with
  something in it, a buyer's order page, a Studio order or request page,
  the plain error pages or the empty made-to-order list (read in source).
- **Open wording decisions for the owner, none built:** "the buyer" or
  "the person who asked" for someone who has asked and not paid; who
  answers messages and troubled orders (which settles the public "we");
  typeface names in the looks' descriptions; "reply to this email" in
  buyers' emails when the site has no contact address.

### C2, the compatibility assessment (`c757a45`, `e30b865`, `6c79432`)

The assessment is [docs/browser-support.md](../browser-support.md). No
site code changed; no polyfill and no dependency was added.

- **The floor.** No support policy is stated anywhere in the project. The
  build already implies Chrome and Edge 111, Safari 16.4 and Firefox 128
  (Vite's target and Tailwind 4's own). The document says so and proposes
  a one-sentence policy **for the owner to confirm**.
- **Features newer than the floor: five,** each harmless without: view
  transitions (detected in script; the look changes at once), subgrid
  (missing only in Chrome 111 to 116; related cards stay whole, their
  pictures do not share a line), `text-wrap`, `fetchpriority` and
  `requestIdleCallback`. Everything else the site and the refinements use
  is at or inside the floor: masks (written with and without the
  prefix), `:has()`, container queries and units, `svh` and `dvh`,
  `color-mix`. No missing fallback was functional, so nothing was added.
- **Accessibility evidence.** The document lists what exists (the axe
  specs, the keyboard and focus tests, the contrast figures measured,
  forced-colours checks) and what is missing for any claim (a person
  with a screen reader, real devices, contrast of words over scenery). No
  conformance is claimed. The axe check now also runs its WCAG 2.2 rule
  (target size); nothing was found (99 passed across the public, Studio
  and shop accessibility specs).
- **WebKit held upload.** In WebKit the wizard's upload test lost its
  photograph in 5 of 10 runs with four workers and in none of 6 run one
  at a time. The cause is not found; the test is unchanged and a check in
  real Safari stays on the staging list.
- **Hydration warning (AU-56).** Nothing guards the fix, because the
  test instance does not render on the server; the document says what a
  guard would take. Not built: a test-infrastructure change.
- **The theme picker's scroll assertion** (failed once under load in
  three packages' runs): a timing assumption in the test, not a race in
  the site. Traced frame by frame: the scroll moved with the test's
  press, before the look changed, with nothing on the page changing size;
  the look was still clipped while the pill opened, and the test tool
  scrolled to reach it. The test now waits for the pill to finish
  opening; its assertions are unchanged; 108 passed in ten repeats. A
  first theory (late fonts) was tested, found wrong and taken back out.
- **Other engines, focused:** seven specs that exercise the newer
  features: Firefox 114 passed, none failed; WebKit 158 passed, 1 failed
  (a test made ambiguous by a renamed button, the same in every engine,
  repaired in `891cf6f`). `studio-focus`, `problems` and `site-home` are
  now in the Firefox and WebKit selection.
- Not verified: no browser at the floor was run (the engines in the
  image are current; floor behaviour is reasoned from version tables,
  from memory, except where a feature could be switched off in Chromium);
  real Safari and iOS touch; Windows High Contrast in a real browser.
- For staging: the Studio's uploads call `crypto.randomUUID()`, so the
  Studio must be served over HTTPS. In Safari on a Mac a mouse press does
  not focus a button, so focus has nowhere to return after a
  mouse-opened dialog there (believed, not tried; keyboard use is
  unaffected).

### C3, final verification (11 December)

The whole of `make ci`, `make e2e` and `make e2e-browsers` on the
finished tree. Each failure was traced to its cause before anything was
changed; no assertion was weakened, and no test was skipped for an
engine.

**Whole `make e2e` runs, in order.**

1. 941 passed, 22 failed, the shop projects not run. Four tests had held
   only in focused runs (`3068871`): the footer spec, because fifteen and
   more pages published by Studio tests each put a link in the public
   footer, which made a plain footer taller than the spec's fixed
   heights (the spec now answers its pages with a site's handful of
   links); the Studio list test, because there are now more than thirty
   drafts and the seeded one was on the second page; the tile test,
   because the gallery asked for its next batch by itself before the
   fourth photograph was shown.
2. 961 passed, 2 failed: the AU-42 comparison page's test compared its
   two panels before the second had come to rest. It now compares them
   once both have (64 of 64 on repeat).
3. 1,095 passed, 3 failed, in the shop projects (`250907d`, `80d9d88`):
    - The gallery on a phone did not load its next batch: the test jumped
      to the document's end, past "More pieces", because the footer with
      the test pages' links is taller than the window. The site asks for
      the next batch only when that link is in or below the window, as
      AU-35 and A1's rule require; the baseline behaves the same. The
      test now goes to the link. For a visitor this arises only where the
      footer is taller than the window and the link is passed in one
      jump; it loads as soon as the link is back in view.
    - A buyer's confirmation was not sent for later orders because the
      three shop projects together pay for more than the application's
      40 order emails a day, past which a confirmation is held back by
      design. The limit is raised for the test instance only
      (`.env.e2e`); the application's default is unchanged.
4. **1,098 passed, none failed.**
5. On the final tree (`63c501d`), with `make ci` and `make e2e-browsers`
   below: 1,097 passed, 1 failed. Made to order switched off and on
   (`shop.teardown.ts`): the test leaves each page as soon as it has
   settled, and the home page asked for its larger picture 39 ms after
   the visit to `/made-to-order` had begun, so the browser cancelled it
   (from the trace). That is the page being left, the case the shop's
   tests already allow for pictures (`watchShop()`); the test now
   allows it too, by the same rule, and any other cancelled picture
   still counts. Both of the project's tests then passed in three
   separate runs.

**Final tree:** `make ci` passed (2,228 PHP tests, 51,136 assertions);
`make e2e-browsers` passed Firefox whole (291) and WebKit apart from the
documented upload limitation (448 passed, 1 failed: `artwork.spec.ts`,
the wizard). A whole `make e2e` with the teardown change, at `5e08e20`:
**1,098 passed, none failed.**

**Firefox and WebKit** (`3e0ad38`, `ffc16d6`, `2842785`): Firefox 289 and
WebKit 440 passed at first, with 2 and 9 failures.

- **A defect, in every engine, found by Firefox:** a sideways drag across
  a one-photograph tile, let go outside it, left the tile believing it had
  been dragged, so the next press on its name, or Enter, did not open the
  piece (AU-21's rule). The tile now forgets a drag at the next key or
  press. Firefox showed it because a keyboard's click there has a
  `detail` of one. The new test step was not run against the old code by
  the steward.
- **Tests written to Chromium's behaviour**, made engine-neutral: where
  text may be selected is read up the tree (Firefox and WebKit report an
  inherited `none` as `auto`); a plain footer is told by having nothing
  over its words but its floor, not by a height (WebKit's phone is 393
  wide, Chromium's 412, the fonts differ); the home page's pictures are
  brought into view before they are asked whether they loaded.
- **Headless WebKit in the test container draws three or four frames a
  second while busy.** The photograph's sweep still runs its length
  (recorded frame by frame: 0.08, then 0.95 over about 700 ms), but the
  test that looked once a frame saw only its start and end, and the
  accessibility check read the Studio's filter menu at the start of its
  fade (1.01:1, though the picture taken just after shows dark words).
  The sweep test watches every amount written; the check waits for the
  menu's fade to finish.
- The documented WebKit upload limitation (`artwork.spec.ts`, the wizard)
  appeared once more, as recorded in `docs/browser-testing.md`.

**Seen once and left:** in one whole run, a small picture on a series'
page was cancelled while loading (`shop-made-to-order.spec.ts`, phone):
choosing a style reorders the views, their pictures are asked for again,
and a second visit to the same address followed while one was still on
its way. The markup is as it was at the baseline; it passed in four
other whole runs; a visitor sees nothing, the picture being on the
screen already. The test's strict rule on cancelled requests is kept.
Also seen once, in a run of another package: two Studio tests on the
phone project timed out at five seconds; not seen again.

**Guide pictures:** forty-five retaken (`63c501d`), synthetic pieces
only.

## 8. Acceptance and engineering closeout (11 December)

The owner's assignment "Final Refinement Acceptance and Engineering
Closeout" of 11 December 2026 accepted the refinement as the candidate
for final acceptance and asked for the last adjustments, an independent
engineering review and a final verification. Nothing was pushed, merged
or deployed; no hosting resource, payment credential or mail service was
touched.

### The owner's decisions (11 December)

| What                   | Decision                                                                                                                                            | Record        |
| ---------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------- | ------------- |
| AU-41 footer scenery   | Put away with six or fewer items shown, back from seven, gallery and made to order, every width; same mechanism                                     | `D-258`       |
| AU-42 featured panel   | Alternative B adopted, with its animation and order corrected; desktop unchanged; comparison removed                                                | `D-259`       |
| AU-44 gallery at 360   | Two columns accepted as built                                                                                                                       | `D-260`       |
| Browser support        | The tiered policy, documented with its sources                                                                                                      | `D-261`       |
| Wording                | "The person who asked" before payment; Cornelia the principal contact; no typeface names in Site settings; a reply asked for only where one is read | `D-262`       |
| Made to order off      | Kept as built: a cart line becomes unavailable, says why, can be removed                                                                            | `D-263`       |
| Unused Radix packages  | Removed                                                                                                                                             | `D-264`       |
| Accepted outcomes      | No hero preload; `fontaine` deferred; no order-to-quote link; deferred register kept; WebP previews checked in staging                              | `D-265`       |
| Email readiness        | A reliable check, no mail service configured (the mechanism is the steward's)                                                                       | `D-266`       |
| Imported alt text      | Existing alternative text kept; new imports described from the title (the wording is the steward's)                                                 | `D-267`       |
| Server-rendering check | Recommended, not built; settled with hosting                                                                                                        | `D-268`, Open |

`D-240` and `D-246` are superseded; `D-229` stands on the desktop layout.

### The work

| Commit    | What                                                                                                 |
| --------- | ---------------------------------------------------------------------------------------------------- |
| `3f668f4` | The two Radix packages removed (and `react-use-previous`, which only one of them used)               |
| `c4ee024` | The importer describes a new photograph from its title; existing rows untouched                      |
| `3d963b2` | `docs/browser-support.md`: the approved policy, every version checked against MDN's data and vendors |
| `f048905` | AU-41 at six and seven                                                                               |
| `6ee5f73` | AU-42 B: picker above, whole photographs, one sequence, order as seen; comparison page removed       |
| `43398d2` | The server-rendering check recommended                                                               |
| `ee3c458` | Requests name "the person who asked" until paid                                                      |
| `4ceb744` | No typeface in a look's description; the styleguide names them                                       |
| `3adf4a8` | Customer emails ask for a reply only where one is read (`WritingBack`)                               |
| `6b290a9` | `site:check-mail`, and the live Home's warning                                                       |
| `f765cac` | Proof that a made-to-order line kept while it is off says why and can be removed                     |
| `6b46b16` | Decisions `D-258` to `D-268`                                                                         |
| `7ad1969` | Review: the mail check judges the mailer by what it is                                               |
| `32b5caf` | Review: two statements in `browser-support.md` corrected                                             |
| `6d0172f` | Review: a visit stopped by a leave guard is given back to its caller                                 |
| `50913fc` | Review: notices wait for dialogs to leave; the phone menu closes as a visit starts                   |
| `8be9f6d` | Review: a reduced-motion test that can see the narrow panel's height                                 |
| `1a9a4ae` | The guide's pictures retaken                                                                         |
| `774bdfa` | Verification: three tests made to wait for what they judge                                           |

**AU-42 as built.** Below 1024 px the order on the page and for the
keyboard is eyebrow, picker, picture, words; on the desktop layout it is
words, picker, picture, and its boxes, headings and tab order are the
same as before at 1024, 1280, 1440 and 1920 px for every piece (0
differences). The panel takes the shown photograph's proportions, never
narrower than 4:3, so a panorama has bands above and below, as B showed.
A change measures the new height, then eases the height while the
photograph cross-fades and the words follow; when the panel shrinks, the
words fade first; when it grows and the new photograph fits the present
height, it fades in at once. A choice made during a change starts from
where the panel is. Reduced motion changes at once. Tested on varied
shapes (upright, panorama, square, wide; long, short and no words)
frame by frame: the picker never moves, nothing seen is cut off, the
words never cross a leaving picture, the height never overshoots.

**AU-41 as built.** The threshold is a per-width table in
`exhibition-page.tsx` (six at each width), which can be changed or
switched off there; made to order lost its own one-row override. Tested
from six to seven and back, by filtering, by the next batch loading, and
by quick changes, at three widths.

### Independent review

Two reviewers that had not built the work read `ead0e21..HEAD`, one the
server (areas 3, 4, 5, 9 and the server side of 1), one the client
(areas 2, 6, 7, 8, 10 and the client side of 1). Nothing critical. Each
finding was read in the code before it was acted on; each fix that
changes behaviour has a test that was run against the old code and
failed there.

| Severity | Finding                                                                                                                                                                    | Disposition                                                                                                                                                                                                  |
| -------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| High     | "Move to trash" with a photo or picture still uploading: the leave guard stopped the visit, the confirmation waited for ever, impossible to dismiss; leaving lost the Undo | Fixed, `6d0172f`, editors and Site settings. Test failed on the old code                                                                                                                                     |
| Medium   | Error notices, Undo messages and the artwork editor's refusals raised while a confirmation was open went into the page the dialog hides (`aria-hidden`), under its veil    | Fixed, `50913fc`: shown once no dialog is left (at most about two seconds). Other one-line toasts are not held back. Whether screen readers now announce them is **not verified**: no screen reader was used |
| Medium   | The phone Studio menu stayed open over the notice of a page that failed                                                                                                    | Fixed, `50913fc`. Test failed on the old code                                                                                                                                                                |
| Medium   | `site:check-mail` passed a mistyped mailer, a renamed `log` transport and SMTP to this machine or Mailpit                                                                  | Fixed, `7ad1969`. Whether a set `MAIL_ONLY_TO` should fail the check is the **owner's question** (staging sets it on purpose); it is printed, and the staging plan says the live site must not have it       |
| Medium   | The reduced-motion test could not see the narrow panel's height ease                                                                                                       | Fixed, `8be9f6d`; the new test failed with the guard removed                                                                                                                                                 |
| Medium   | No test pressed again after an expired token or a sign-out                                                                                                                 | The token case now does (`50913fc`; its stub had never been removed). The sign-out case through the sign-in tab is **not added**; the autosave editors' tests cover that journey                             |
| Low      | The order page's background check, failing, was told as the failure of what she pressed                                                                                    | Fixed, `50913fc`; not covered by a browser test                                                                                                                                                              |
| Low      | The session check's code failing to load left no notice                                                                                                                    | Fixed, `50913fc`; not covered by a test                                                                                                                                                                      |
| Low      | Imported photographs' alternative text ends with her labels (267 on the development site), which would be public if that data were published                               | Kept, as instructed (`D-267`). Before any archive data is published, the catalog work must rewrite it: **owner's decision**                                                                                  |
| Low      | Changing the quantity of a sold-out line by a direct request accepts 1 to 10                                                                                               | Not changed: the line stays blocked and checkout reads stock again; it would touch cart code for no visible effect                                                                                           |
| Low      | A note typed on an order or request while another action is in flight is replaced by the stored one (from before this branch)                                              | Not changed; recorded                                                                                                                                                                                        |
| Low      | An Undo message counts down under a dialog opened after it                                                                                                                 | Not changed (design); recorded                                                                                                                                                                               |
| Low      | The featured panel's cross-fade can jump on a quick second choice                                                                                                          | Aesthetic: for the **owner's eye**; not changed                                                                                                                                                              |
| Low      | Two wrong statements in `browser-support.md`                                                                                                                               | Fixed, `32b5caf`                                                                                                                                                                                             |
| Low      | The footer's quick-change tests do not reliably produce the race; fixed waits before "nothing more was sent" checks                                                        | Recorded. The waits can only let a fault through on a busy machine, never fail falsely                                                                                                                       |
| —        | The WebKit upload limitation                                                                                                                                               | Stays documented; real Safari still owed                                                                                                                                                                     |

Found sound by the reviewers, in short: the 419 and sign-out handling on
the server; authorization on every changed route (no route changed);
checkout, quotes and webhooks (no new state transition); made to order's
one gate, which every public path goes through; no label, file name or
EXIF in any public answer; the caption migration (additive, reversible)
and test isolation; the save queue, focus return and double-submit
guards; the carousel's and footer's motion code; nothing above the
browser floor used without a fallback; every changed test assertion
traced to an approved change.

### Final verification

On `8be9f6d`, the tree with every change of the closeout but the three
test corrections below and the documents:

| Check                        | Result                                                                                                                                                                                                                                                                                                                                     |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `make ci`                    | Passed: 2,239 PHP tests (51,286 assertions), formatting, lint, types, PHPStan, the build                                                                                                                                                                                                                                                   |
| `make e2e`, whole (Chromium) | 970 passed, 497 skipped, 2 failed (below), and **172 did not run**: the shop's three projects and its set-up depend on the public projects, and the footer failure on the tablet stopped them. This line first left them out (corrected 11 December). The accessibility checks of the public site and the Studio are part of it and passed |
| `make e2e-browsers`, Firefox | 293 passed, 67 skipped, none failed                                                                                                                                                                                                                                                                                                        |
| `make e2e-browsers`, WebKit  | 453 passed, 74 skipped, 3 failed (below)                                                                                                                                                                                                                                                                                                   |

The five failures:

- **The footer's tablet test of a gallery that loads more** (Chromium): a
  test's own failure. A next batch the site asked for was still passing
  through the test's answering of pages when the test ended, and its
  answer, gone with the page, was reported as the test's failure. Every
  assertion of the test had passed. The tests now let go of the pages
  they answer when they end (`774bdfa`).
- **The Studio's accessibility check of the question before a collection
  is removed** (WebKit): 4.43:1 on `#efefef`, read part way through the
  question's fade; the picture taken just after shows it whole, on white.
  The second time headless WebKit was caught at the start of a fade (the
  first was the filter menu, §7). The check now waits, for every Studio
  screen, for whatever is opening to finish (`774bdfa`).
- **The narrow home page's eased height** (WebKit, the phone; three times
  in three when run again): the click that starts a change landed late in
  the recording's 1.4 seconds, and the recording ended part way through
  the change. Its last frames read 965, 614 and 602 px, between the 1,027
  before and the 587 after: the height was easing, and the test stopped
  watching. The recording now runs on for its length once the height
  begins to change, and the test also asks that its last frame be the
  height the section keeps, so a change missed is a failure, not a pass
  (`774bdfa`).
- **A drag on a tile before its next photograph has arrived**
  (`public-tile-photos.spec.ts`, Chromium desktop): two pictures where one
  was expected, once. Neither the test nor the tiles changed in this
  closeout; run again six times (desktop and tablet, three each), it
  passed every time. Seen once and left. It failed again in the first
  attempt at the final gate, on the tablet: the test held the next
  photographs back for 1.2 seconds, which a loaded whole run outlasted
  before the test looked. They are now held until the test lets them
  through (`fc5919d`).
- **The wizard's held upload** (`artwork.spec.ts`, WebKit): the documented
  limitation (`docs/browser-testing.md`).

After the corrections (`774bdfa`), the specs they touch were run again:
in Chromium, the Studio's accessibility checks, the narrow home page and
the footer, twice each on every project that runs them, **160 passed,
none failed**; in WebKit, the Studio's accessibility checks and the
narrow home page three times each, **75 passed, none failed**. The whole
`make e2e` was not run again after these test-only changes; it is run
again, the shop included, as the final gate recorded in
[project-status.md](../project-status.md#final-engineering-acceptance-and-deployment-preparation-11-december).

`make guide-screenshots`: 13 passed, 9 skipped (the laptop-only pictures
on the phone). The requests and quotes pictures now read "the person who
asked"; the others differ by their dates and times (`1a9a4ae`).

Earlier in the closeout, each of the review's fixes was checked against
the code before it: with the fixes taken out, the tests for H1, M1 and
M2 failed, and the reduced-motion home test failed with the motion check
removed (4 and 9 heights where 2 are allowed). An earlier version of
that last test passed with the check removed; it was replaced, not kept.

**Not verified:** real Safari on a Mac or an iPhone, real Firefox,
Windows High Contrast, a screen reader, email clients, Stripe in test
mode, and anything on the host.

**Visual evidence** (git-ignored, under
`storage/app/design-audit/2026-12/closeout/`): `au42/`, the home page's
featured panel at 360, 390, 768 and 834 px at rest for each shape and
part-way through changes, and the desktop before and after at four
widths with their measurements; `au41/`, the gallery with six and with
seven pieces on a phone, a tablet and a desktop.

**Development data:** unchanged. 274 photographs, no caption filled,
142 pieces on the site and 2 in the trash, the 267 alternative texts
with labels as they were, no pending migration. The development site
answers on 8000 and 5173.
