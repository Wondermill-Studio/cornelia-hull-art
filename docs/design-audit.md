# Frontend design audit, December 2026

An audit of the public site and the Studio as they stand on
`design-refinement-themes` at `959d413`, made at the owner's request on 10
December 2026 with Anthropic's `frontend-design` skill. It is a record of
what was found and a proposal. **Nothing in it has been implemented, and
nothing is to be until the owner has chosen what to adopt** (`D-235`).

> **Since (10 December 2026).** The owner has chosen. His disposition of
> every recommendation, and the record of the work that follows, are in
> [plans/final-refinement.md](plans/final-refinement.md) (`D-238` to
> `D-243`). Where that register differs from a proposal below, the
> register wins. This document is left as it was written: its evidence,
> ratings and proposals are the historical record.
>
> **Implemented (11 December 2026).** The register's State column gives
> each recommendation's outcome (done, partly, dropped, deferred, or for
> the owner's eye), and section 7 of that plan records how each was
> built and checked. In short: everything approved was built except
> AU-32, measured and dropped; AU-42, prepared as a comparison only; and
> the deferred AU-15 and AU-62 to AU-69. AU-29 and AU-39 were adopted in
> part.

- What the project is: [project-brief.md](project-brief.md)
- Where it stands: [project-status.md](project-status.md)
- Decisions referred to as `D-nnn`: [decisions.md](decisions.md)

Contents: [1 Summary](#1-summary) ·
[2 How it was done](#2-how-the-audit-was-done-and-what-its-evidence-is-worth) ·
[3 Ratings](#3-current-quality-by-area) ·
[4 What to keep](#4-what-works-and-should-be-kept) ·
[5 Register](#5-recommendation-register) ·
[6 Notes on each recommendation](#6-notes-on-each-recommendation) ·
[7 Adaptive footer scenery](#7-adaptive-footer-scenery-the-owners-requirement) ·
[8 Sequence](#8-proposed-implementation-sequence) ·
[9 Not evaluated](#9-what-could-not-be-evaluated) ·
[10 Verification](#10-verification-and-acceptance-for-the-eventual-work) ·
[11 Questions](#11-questions-for-the-owner)

## 1. Summary

The site is in good order. Its identity is its own: five painted
landscapes, the artist's signature, one glass panel, quiet type, and a
voice that says plainly what happens next. Nothing found calls for a
redesign, and several areas need no change at all. On the brief's scale the
site as a whole sits at about **80**: a strong implementation with a
limited set of remaining issues.

What remains falls into four kinds.

1. **A handful of places where the screen and the truth part.** A quantity
   or note typed in the cart but not saved is left out of the order without
   a word (`AU-01`). In the Studio the answer to an action can appear above
   the visible window (`AU-04`), a quote can be sent without its amount
   being read back (`AU-05`), and an undo message can cover a dialog's
   Cancel button (`AU-06`). None moves money wrongly; each can mislead.
2. **Failure has no designed presentation.** A server error, an expired
   form, a lost connection or a script that will not load shows a framework
   dialog, a blank page or nothing (`AU-02`, widening the known `D-163`),
   and two requests retry without pause when they fail (`AU-03`).
3. **Composition at the edges of the range.** The header navigation wraps
   at tablet width (`AU-12`); header and footer scenery stack on short
   pages (`AU-41`, the owner's requirement); the featured panel leaves
   large voids on phones when pieces differ in shape (`AU-42`); artwork
   pages lose their measure on very wide screens (`AU-45`); the Studio's
   sidebar and thumbnail editor do not fit a 768-pixel-high laptop
   (`AU-24`, `AU-25`).
4. **Catalog content.** What a visitor will actually notice most is not
   layout: working labels such as "Screenshot" shown as captions, a phone
   screenshot standing in for a photograph, almost no authored thumbnails,
   and no sizes or descriptions (`AU-17`). That is the artist's and the
   owner's to settle, not development.

Two matters are flagged as **significant accessibility** findings so that
they are not lost in the ratings: keyboard focus in the Studio (hidden
behind the save bar and dropped when dialogs close, `AU-07`), and the theme
dot that is nearly invisible in the dark theme (`AU-13`). One wording
matter touches **security** in the sense of disclosure: the role
descriptions do not say that an administrator sees buyers' names and
addresses (`AU-10`). No finding is a data-integrity or security defect in
the enforcing code; where enforcement was tried, it held.

**No test, lint, type-check, build or accessibility scanner was run for
this audit**, and the eight commits from `a094f40` to `959d413` have still
never been checked by a tool (`AU-16`). The ratings here are design
judgements, not measurements, and certify nothing.

## 2. How the audit was done, and what its evidence is worth

Eight auditors worked in parallel on 10 December, each with one scope:
home, header, footer and content pages; gallery, artwork pages and made to
order; buying, requesting and contacting; the Studio's catalog side; the
Studio's operational side and signing in; the scenery and the footer
requirement; the frontend's source; and accessibility, interface states
and wording across everything. Each read the code and looked at the
running site in a headless Chromium with scripts of its own, at 360, 390,
768, 1024, 1366, 1440, 1920 and 3440 pixels wide and in the five themes
(every page was not seen in every theme at every size; each report lists
what was). The steward then read all eight reports, opened the screenshots
behind the most consequential findings, and re-read the source behind
others. Those are marked **✓** in the register.

Evidence is of five kinds, and the register says which each finding rests
on:

| Mark  | Meaning                                                                                                                                                |
| ----- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| **O** | Observed: rendered behaviour an auditor saw, with a screenshot or a measurement read from the page                                                     |
| **E** | Observed under emulation: the real page with its data, a response or a media setting altered in the auditor's own browser. Nothing on a server changed |
| **S** | Source: read in the code, not seen running                                                                                                             |
| **R** | Reported: taken from the project's documents or an earlier builder's report, not re-checked                                                            |
| **J** | Judgement: a design opinion                                                                                                                            |

Limits that apply to everything below:

- **Chromium only, in a container.** No Firefox, no Safari, no real phone,
  no touch but emulated touch, no screen-reader speech.
- **The public site was seen on the development site**, read-only, with
  the real development catalog. Content variations (a sold piece, six
  series, no featured piece) were emulated in the browser.
- **The Studio and every flow that writes were seen on the browser-testing
  instance**, because the development Studio needs the owner's second
  factor. That instance's scripts were compiled before `a094f40`, so two
  small Studio changes were judged from source only (the "Featured on
  homepage" checkbox and the list's featured mark), and the public pages
  seen there carried the older header and footer.
- **Contrast figures are spot calculations** from colours read off the
  page or sampled from screenshots. They are not a conformance statement.
- **Timings show the order of events**, not production speed.
- The development site renders pages on the server (`config/inertia.php`);
  the host is expected not to (`D-151`). Three findings depend on which is
  true in production and say so.

The eight full reports, their scripts and about 900 MB of screenshots are
kept in the owner's checkout only, under `storage/app/design-audit/2026-12/`
(git-ignored: the screenshots show artwork, which is never committed).
Each report is `<scope>/findings.md` there. This document is the durable
record; it names the report behind each finding so the detail can be found
while those files exist.

## 3. Current quality by area

Scale, as the brief set it: 0–39 significant deficiencies; 40–59
functional but substantial improvement needed; 60–74 good foundation with
noticeable refinement opportunities; 75–89 strong with limited remaining
issues; 90–100 exceptionally well resolved for its purpose. **These are
subjective design ratings on spot evidence**, in steps of 5 where the
auditors' drafts allowed.

### Public site

| Area                                            | Rating | Basis                                                                                                                                                                                               |
| ----------------------------------------------- | ------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Artistic identity and cohesion                  | 90     | Five distinct painted places, one signature, one panel, consistent type; each theme has its own headline and face and all read as one site (O, J)                                                   |
| Scenery and decoration                          | 90     | The hero fade and the ultrawide dissolve are unusually well resolved, seen in all five themes at three sizes (O). On phones the scenery is a reduced experience, by an accepted crop: about 70      |
| Scenery on short pages                          | 45     | Header and footer paintings sit about 40 px apart on made to order and thin gallery results (O ✓). The subject of the owner's requirement, `AU-41`                                                  |
| Home: hero                                      | 90     | One painting, one line, one button, her signature. Only fault: the tagline's line break on narrow screens (O)                                                                                       |
| Home: featured panel, desktop                   | 90     | Holds with every content variation constructed. No change recommended (O, E)                                                                                                                        |
| Home: featured panel, phone and tablet          | 65     | Sound for pieces of one shape; large voids with the catalog's usual mix, and chooser and picture never share a phone screen (E ✓)                                                                   |
| Home: collections, "Turn it over", About teaser | 70     | Clear order; photographs overrun the pebble shapes and the two faces are unlabelled (O ✓)                                                                                                           |
| Header, navigation, phone menu                  | 80     | Distinctive and well made from 1024 px; wraps at 768 (O ✓). About 90 once that is corrected                                                                                                         |
| Footer and theme control                        | 85     | A quiet colophon in the light themes; the dot disappears in the dark one (O, measured)                                                                                                              |
| Gallery and filters                             | 85     | Holds across eight widths and five themes; a placed tile never moves; filters cannot lead to nothing. A stray link on the empty state and an undecided phone rule (O)                               |
| Photographs inside a tile                       | 90     | Every documented behaviour worked by mouse, touch and keyboard, with reduced motion. The best interaction on the site (O)                                                                           |
| Artwork pages                                   | 70     | Respectful of the pictures and clear about buying; the least finished page: a repeating strip, no measure on wide screens, zoom opening on blank cloth (O ✓)                                        |
| Made to order list                              | 80     | One series and three or more are resolved; two is acceptable. Missing only what the owner already asked about (O, E)                                                                                |
| Series and request pages                        | 80     | The two ways of buying are distinct and well worded; the request page is exemplary (O)                                                                                                              |
| Content pages and not found                     | 85     | Good measure, hierarchy and words; short and long pages sit properly. No change recommended beyond two small points (O, E)                                                                          |
| Cart, checkout, order, quote                    | 80     | Voice and state coverage are strong and money behaved correctly in every flow run; unsaved edits, the "confirming" screen and a mute paid page hold it back (O ✓)                                   |
| Customer emails                                 | 65     | Wording about 85, dress about 40: the framework's stock template (O)                                                                                                                                |
| Motion and gestures                             | 90     | One orchestrated idea, short durations, nothing under reduced motion. No change recommended (O)                                                                                                     |
| Responsive behaviour                            | 80     | No sideways scroll where measured from 320 to 3440; faults are at 768 (header), on phones (featured panel, tile captions) and above 1700 (artwork pages)                                            |
| Accessibility                                   | 80     | Keyboard reach, focus over scenery, text contrast in five themes, structure, reflow and reduced motion held under spot measurement. Narrow exceptions (`AU-13`, `AU-37`, `AU-38`). Speech not heard |
| Interface states                                | 65     | Empty, refused and commerce states are well resolved; everything on the failure side is not (`AU-02`, `AU-03`)                                                                                      |
| Interface wording                               | 85     | Specific, calm, honest about money. A mixed speaker and a few doubled names remain (S)                                                                                                              |

### Studio

| Area                            | Rating | Basis                                                                                                                                          |
| ------------------------------- | ------ | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| Home and navigation             | 80     | Says what needs her, in her words. The sidebar's foot is hidden on a laptop (O ✓)                                                              |
| Artwork list, wizard and editor | 80     | The state sentence, one status line, leave guards and undo make saving understandable. A stale error (seen once) and a heavy bar on phones (O) |
| Photographs                     | 80     | Refusals, recovery of abandoned uploads and focus handling are well done. Upload gives no sign in view on a laptop (O)                         |
| Thumbnail editor                | 65     | Thoughtful and fully keyboard-operable; does not fit a laptop screen, and Escape discards silently (O ✓)                                       |
| Pages and the text editor       | 70     | Writing works and refusals are clear; its actions behave differently from a piece's for the same words (O)                                     |
| Site settings                   | 65     | Each section is clear; one very long page with two saving rules, and no way to try a look in production (O, S)                                 |
| Made-to-order series            | 80     | Mirrors the artwork editor. Rated on an empty draft and one existing series (O)                                                                |
| Orders                          | 75     | State and next step unmistakable; the Studio never moves money. Answers off-screen and an ambiguous item name (O ✓)                            |
| Requests and quotes             | 70     | The life cycle reads clearly; the answer is furthest off-screen here and the price is not read back (O ✓)                                      |
| Messages, People, Activity      | 85     | Simple, guarded and worded for the person looking. Small points only (O)                                                                       |
| My account and sign-in pages    | 80     | Consistent vocabulary and calm pages; tab order on sign-in is scrambled (O). Passkeys not exercised                                            |
| Dialogs, messages and states    | 65     | Dialog wording and safe defaults are a strength; both feedback mechanisms can be missed, and failure pages are the framework's (O ✓)           |
| Accessibility                   | 65     | Good labelling and live regions; focus hidden behind the save bar and lost after dialogs on every editing session (O). Near 80 once corrected  |
| Wording                         | 85     | Strong plain-language writing; "invitation", "requester" and a scatter of doubled verbs (S)                                                    |
| Phone and tablet                | 80     | Nothing overflows and targets are large; pages get very long                                                                                   |

### Source

| Area                           | Rating | Basis                                                                                                                                                                                                                                                                      |
| ------------------------------ | ------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Shared exhibition components   | 85     | Clear parts with content slots and no commerce knowledge, used by two real pages. No change recommended (S)                                                                                                                                                                |
| Component architecture overall | 70     | Public site well divided; a page frame copied across eight pages, a dozen dead files, two near-twin Studio sections and two very large screens (S)                                                                                                                         |
| Tokens and styling consistency | 90     | One known colour literal, no font name, five themes with identical sets of 45 tokens (S, by scan)                                                                                                                                                                          |
| Motion architecture            | 85     | Tokens, presets, a lazy chunk that fails safely, reduced motion applied twice over. The navigation keeps its own numbers (S)                                                                                                                                               |
| Rendering and layout stability | 70     | Pictures reserve their place and `sizes` is exact in the tested range. The hero waits for all scripts in a compiled build, `sizes` overstates on wide screens, the footer flashes in ahead of each gallery batch (O on a stale build, S). **Not a production measurement** |
| Robustness of the page shell   | 45     | Not found is themed and stale tabs are handled; every other failure is unpresented (O, E ✓)                                                                                                                                                                                |
| Documentation                  | 75     | Thorough and mostly true; about a dozen statements have fallen behind the code (S)                                                                                                                                                                                         |

### Not design

| Area                     | Rating | Basis                                                                                      |
| ------------------------ | ------ | ------------------------------------------------------------------------------------------ |
| Catalog content as shown | 45     | Expected at this stage, and what will most shape a visitor's impression (O ✓). See `AU-17` |

## 4. What works and should be kept

Recommended for preservation. Changing any of these would cost more than
it gained.

**Identity and scenery**

- The hero: one painting, one line, one button, her signature. Adding to
  it would spend the page's one bold moment twice.
- One scenery stage with four registers and all its geometry in CSS; the
  long eased fade under the hero; the ultrawide dissolve into a blurred
  echo of the painting.
- The two footer registers (a full shoreline after scenic pages, a quiet
  ghost of it after working pages), and the footer's place on every page
  without header scenery. Measured on seven such page types at thirteen
  sizes, it already does what the owner's requirement asks there.
- Scenery that stays in place between Home and Gallery while the words
  leave and arrive. It is the site's signature transition.
- The signature logo recoloured per theme; the navigation's glow and drawn
  underline; the plain phone menu and its focus handling (`D-226`).

**Exhibition and artwork**

- The gallery's header: one panel, a large title, three small round
  controls and a quiet status line, from 360 to 3440 wide.
- Tiles that never move once placed, with one photograph requested per
  tile until someone shows interest.
- The sweep inside a tile. Its values (0.3, 0.5 px/ms, 10 px) are well
  judged and should not be tuned.
- Filters as real addresses with counts, empty options left out.
- Whole photographs on the artwork page, never cropped.
- Commerce said quietly and the same way everywhere ("Original: $15",
  "SOLD"). A badge, ribbon or coloured price would be out of keeping.
- The featured panel from 1024 px up, with chips and no timer.
- Made to order as the gallery's companion, including the single-series
  composition with its stacked title.
- The exhibition components' boundaries: a tile that knows nothing about
  selling, and one status part that already serves both empty lines.

**Commerce and words**

- The voice: every message says what happened and what to do, in the
  artist's register. Do not "warm it up".
- Prices from the server with changes named exactly; the quote page as one
  panel; request pages that never show a price; the disabled Check out
  that explains itself; inline confirmation for cancelling.
- The forms: visible labels, hints, "(optional)", errors beside fields
  with focus moved to the first, sensible input types, 44 px controls.
- The request page ("costs nothing and commits you to nothing"): the best
  wording on the site.

**Studio**

- The sentence under every editor's title, one place for "is my work
  saved?", and "Before it can go on the site" as a to-do list of links.
- Nothing is ever deleted, and the screens say so.
- One status and one "what to do next" sentence on every order and
  request; the "Needs your attention" panel; that the Studio never moves
  money.
- Confirmation dialogs: a question naming the thing, a button named for
  the action, focus on the safe choice.
- The sign-in vocabulary, used the same way on every screen and email;
  sign-in pages that stay plain.
- The save queue, upload recovery and leaving guards, which are the model
  for how the rest should answer failure.

**System**

- Token discipline and five structurally identical themes.
- Motion that fails soft and honours reduced motion twice over.
- Artwork images that always reserve their place.
- The lint guard on `usePage` in site and exhibition code (`D-160`).

**Evaluated and found to need no change:** the hero; the desktop featured
panel; the tile sweep and its discoverability (dots are enough); the
gallery grid and virtualisation (not justified at 142 pieces); the one- and
many-series compositions; content pages and not found; motion; the
exhibition architecture; the Studio's People and Activity screens;
skeletons or spinners for photographs (the quiet reserved boxes suit the
site).

## 5. Recommendation register

Each recommendation has a stable identifier, `AU-nn`. Columns: **V**
visual impact, **U** usability impact, **T** technical value, **E**
implementation effort, **R** regression risk, **C** confidence, **P**
overall priority; all 0–100. For E and R a higher number means more work
and more risk. P is a considered judgement, not an average: a small, safe,
well-evidenced correction outranks an ambitious one. **Ev** is the kind of
evidence (section 2); ✓ means the steward re-checked it.

Flags: **A11y** accessibility, **Func** functional correctness, **Data**
data integrity, **Sec** security. A flag in bold marks a significant
matter.

### Group 1 — Corrections before staging or launch

| ID    | Recommendation                                                             | Where                            | V   | U   | T   | E   | R   | C   | P   | Ev               | Flag              |
| ----- | -------------------------------------------------------------------------- | -------------------------------- | --- | --- | --- | --- | --- | --- | --- | ---------------- | ----------------- |
| AU-01 | Cart edits typed but not saved are left out at Check out                   | Cart                             | 5   | 75  | 60  | 25  | 20  | 90  | 90  | O ✓              | **Func, Data**    |
| AU-02 | One designed presentation for failure (`D-163`, widened)                   | Whole site                       | 35  | 70  | 70  | 45  | 30  | 85  | 85  | E, S ✓           | **Func**          |
| AU-03 | Two requests retry without pause when they fail                            | Gallery; Studio drafts           | 5   | 40  | 80  | 15  | 20  | 85  | 85  | E, S ✓           | **Func**          |
| AU-04 | The Studio's answer to an action appears off-screen                        | Order and request pages          | 20  | 85  | 40  | 25  | 20  | 90  | 85  | O ✓              | **Func**          |
| AU-05 | A quote is sent without its amount being read back                         | Request page                     | 15  | 70  | 35  | 20  | 15  | 85  | 80  | O ✓              | **Func**          |
| AU-06 | The undo message covers dialog buttons; toasts are small and brief         | Studio                           | 45  | 60  | 25  | 20  | 20  | 90  | 80  | O ✓              | Func              |
| AU-07 | Studio keyboard focus: hidden behind the save bar, lost when dialogs close | Studio                           | 5   | 50  | 45  | 15  | 10  | 90  | 80  | O                | **A11y**          |
| AU-08 | A corrected refusal does not clear, and the save buttons go dead           | Studio editors                   | 10  | 50  | 50  | 30  | 30  | 70  | 70  | O ✓ (once)       | Func              |
| AU-09 | The same action gets the same guard everywhere                             | Studio pages, quotes, thumbnails | 15  | 55  | 30  | 30  | 25  | 85  | 70  | O, S             | Func (mild)       |
| AU-10 | Role descriptions say what an administrator can see                        | Studio People                    | 0   | 45  | 30  | 5   | 5   | 90  | 80  | O                | Sec (disclosure)  |
| AU-11 | "Will not be sent" names the exact item and the amount                     | Studio orders                    | 5   | 50  | 25  | 10  | 10  | 90  | 75  | O                | Func              |
| AU-12 | The header navigation wraps between 768 and 900 px                         | Every public page                | 55  | 35  | 20  | 10  | 15  | 90  | 85  | O ✓              | —                 |
| AU-13 | Blue hour: the theme dot, the current nav item and the page-load line      | Public chrome                    | 20  | 40  | 20  | 10  | 5   | 90  | 80  | O, measured      | **A11y**          |
| AU-14 | An empty filtered gallery offers "Earlier pieces"                          | Gallery                          | 10  | 20  | 30  | 5   | 5   | 95  | 80  | O, S ✓           | Func (minor)      |
| AU-15 | The "confirming" order page serves two opposite situations                 | Order page                       | 15  | 65  | 40  | 35  | 30  | 65  | 65  | O (fake gateway) | Func              |
| AU-16 | Check the eight unverified commits before building on them                 | Whole branch                     | 5   | 10  | 60  | 15  | 10  | 95  | 90  | S, R             | Func (candidates) |
| AU-17 | Catalog content before the site is public                                  | Development catalog              | 70  | 30  | 0   | 60  | 5   | 85  | 80  | O ✓              | — (content)       |

### Group 2 — High value, low effort

| ID    | Recommendation                                                                       | Where                          | V   | U   | T   | E   | R   | C   | P   | Ev                   | Flag                  |
| ----- | ------------------------------------------------------------------------------------ | ------------------------------ | --- | --- | --- | --- | --- | --- | --- | -------------------- | --------------------- |
| AU-18 | Sign-in: tab order, "Show password", the arrival message                             | Sign-in page                   | 10  | 30  | 20  | 10  | 10  | 85  | 70  | O                    | A11y                  |
| AU-19 | "More from …" becomes the piece's neighbours                                         | Artwork page                   | 30  | 60  | 30  | 20  | 10  | 85  | 80  | O, S ✓               | —                     |
| AU-20 | Zoom opens on the middle of the photograph                                           | Artwork and series pages       | 30  | 50  | 15  | 10  | 10  | 85  | 75  | O ✓                  | —                     |
| AU-21 | A drag is never a click, on single-photograph tiles too                              | Gallery tiles                  | 0   | 30  | 20  | 15  | 15  | 80  | 60  | O                    | —                     |
| AU-22 | The hero tagline breaks only between phrases                                         | Home                           | 45  | 15  | 10  | 10  | 10  | 90  | 75  | O                    | —                     |
| AU-23 | "Turn it over": label the two faces                                                  | Home                           | 15  | 30  | 5   | 5   | 5   | 80  | 65  | O ✓                  | —                     |
| AU-24 | My account, View the site and Sign out always in view                                | Studio sidebar                 | 30  | 65  | 20  | 20  | 20  | 90  | 80  | O ✓                  | —                     |
| AU-25 | The thumbnail editor fits a laptop screen                                            | Studio                         | 45  | 65  | 20  | 40  | 35  | 85  | 75  | O ✓                  | —                     |
| AU-26 | Upload progress where she is looking                                                 | Studio photographs             | 25  | 60  | 15  | 25  | 20  | 85  | 70  | O                    | —                     |
| AU-27 | The action bar on a phone; punctuation of the status                                 | Studio editors                 | 35  | 40  | 10  | 20  | 25  | 85  | 60  | O                    | —                     |
| AU-28 | The cart's quantity field always shows what the cart holds                           | Cart                           | 10  | 50  | 45  | 25  | 20  | 85  | 70  | O, E                 | Func (minor), A11y    |
| AU-29 | After paying: a way to ask for help, a word about the email, the way back to a quote | Order page                     | 15  | 55  | 25  | 20  | 10  | 85  | 75  | O                    | Func (wrong link)     |
| AU-30 | The cart's waiting notice, and the notice after a lapsed payment                     | Cart                           | 20  | 45  | 20  | 15  | 10  | 85  | 65  | O                    | A11y (targets)        |
| AU-31 | Buying buttons say they are working; the trash dialog waits for its answer           | Public commerce; Studio        | 20  | 40  | 20  | 20  | 10  | 75  | 60  | O                    | —                     |
| AU-32 | Preload the hero scenery                                                             | Page template                  | 30  | 40  | 60  | 10  | 10  | 75  | 75  | O (stale build), S ✓ | —                     |
| AU-33 | `sizes` capped above the panel's width; two home sections corrected                  | Gallery, made to order, Home   | 0   | 20  | 55  | 10  | 10  | 90  | 70  | O, S ✓               | —                     |
| AU-34 | Studio parts of the shell leave public pages                                         | App shell                      | 0   | 20  | 50  | 15  | 15  | 85  | 65  | O, S ✓               | A11y (minor)          |
| AU-35 | The gallery's next batch is fetched sooner on tall windows                           | Gallery                        | 25  | 30  | 35  | 5   | 10  | 75  | 65  | O                    | —                     |
| AU-36 | A quiet "by request" note in a series tile's price line                              | Made to order                  | 25  | 45  | 25  | 20  | 10  | 80  | 70  | O, S                 | —                     |
| AU-37 | Four faint focus rings                                                               | Commissions; Studio; tile dots | 10  | 25  | 20  | 10  | 5   | 85  | 65  | O, measured          | A11y                  |
| AU-38 | A long word in a title cannot push a page sideways                                   | Display headings               | 5   | 15  | 30  | 5   | 5   | 90  | 60  | E                    | A11y (future content) |
| AU-39 | Wording corrections                                                                  | Site and Studio                | 5   | 35  | 15  | 25  | 15  | 80  | 65  | S, O                 | —                     |
| AU-40 | Studio lists: where the status sits, a Trash link, "Copy the email address"          | Studio lists                   | 30  | 40  | 15  | 15  | 20  | 80  | 60  | O                    | —                     |

### Group 3 — Design refinements

| ID    | Recommendation                                                                                         | Where                           | V   | U   | T   | E   | R   | C   | P   | Ev        | Flag               |
| ----- | ------------------------------------------------------------------------------------------------------ | ------------------------------- | --- | --- | --- | --- | --- | --- | --- | --------- | ------------------ |
| AU-41 | **Adaptive footer scenery (the owner's requirement, `D-233`; direction since revised, see section 7)** | Scenery and layout              | 60  | 15  | 55  | 55  | 45  | 75  | 85  | O ✓, E, J | —                  |
| AU-42 | The featured panel below the desktop layout                                                            | Home                            | 60  | 60  | 20  | 40  | 35  | 65  | 70  | O, E ✓    | —                  |
| AU-43 | Made to order with nothing public: an empty state, not a 404 (`D-234`)                                 | Made to order                   | 35  | 40  | 40  | 40  | 25  | 80  | 70  | S ✓, E    | —                  |
| AU-44 | Phone grids: the column rule and the tile title                                                        | Gallery, made to order          | 45  | 35  | 15  | 25  | 20  | 70  | 60  | O, E      | —                  |
| AU-45 | Artwork and series pages keep a measure on wide screens                                                | Artwork, series                 | 45  | 20  | 20  | 10  | 15  | 85  | 70  | O         | —                  |
| AU-46 | Five small refinements to the artwork page                                                             | Artwork, series                 | 30  | 15  | 10  | 20  | 15  | 75  | 50  | O ✓       | —                  |
| AU-47 | "Find your way in": photographs inside their pebbles                                                   | Home                            | 50  | 10  | 10  | 15  | 10  | 70  | 55  | O ✓       | —                  |
| AU-48 | A fixed place for the price in cart and order lines                                                    | Cart, order                     | 45  | 30  | 15  | 25  | 15  | 85  | 55  | O         | —                  |
| AU-49 | The cart in the phone header while it holds something                                                  | Header                          | 10  | 45  | 10  | 15  | 15  | 60  | 55  | E         | —                  |
| AU-50 | Site settings: a way around the page, and a way to try a look                                          | Studio                          | 30  | 45  | 15  | 25  | 15  | 75  | 55  | O, S      | —                  |
| AU-51 | One "before it can go on the site" list when publishing is refused                                     | Studio wizard                   | 25  | 40  | 20  | 30  | 25  | 85  | 50  | O         | —                  |
| AU-52 | Customer emails wear the site's dress; replies always reach someone                                    | Emails                          | 40  | 20  | 15  | 30  | 15  | 75  | 50  | O         | —                  |
| AU-53 | Three edge states of the shop                                                                          | Series page, Studio order, cart | 15  | 35  | 20  | 20  | 10  | 70  | 45  | O, S      | Func (conditional) |
| AU-54 | Keyboard focus in the navigation; forced colours                                                       | Header, theme pill, buttons     | 10  | 20  | 15  | 10  | 5   | 65  | 45  | O, E      | A11y (minor)       |
| AU-55 | One speaker: "Cornelia", "we" or nobody                                                                | Public and Studio words         | 0   | 15  | 5   | 15  | 10  | 55  | 40  | S         | —                  |

### Group 4 — Technical clean-ups and consolidation

| ID    | Recommendation                                                    | Where                        | V   | U   | T   | E   | R   | C   | P   | Ev   | Flag                       |
| ----- | ----------------------------------------------------------------- | ---------------------------- | --- | --- | --- | --- | --- | --- | --- | ---- | -------------------------- |
| AU-56 | Element ids agree between server and browser under reduced motion | Page transition              | 0   | 15  | 55  | 15  | 30  | 85  | 55  | O, S | A11y (minor), Func (minor) |
| AU-57 | Remove dead and unreachable code                                  | `resources/js`, `app.css`    | 0   | 0   | 35  | 10  | 10  | 80  | 50  | S    | —                          |
| AU-58 | A shared page frame and breadcrumb; a shared Studio section       | Public pages; Studio         | 0   | 0   | 45  | 30  | 20  | 85  | 45  | S    | —                          |
| AU-59 | The navigation's timings: tokens, or a recorded exception         | Navigation, theme cross-fade | 0   | 0   | 35  | 15  | 15  | 85  | 35  | S    | —                          |
| AU-60 | Documents brought back in step with the code                      | `docs/`, guide               | 0   | 5   | 30  | 10  | 0   | 90  | 60  | S    | —                          |
| AU-61 | Mechanical polish: apostrophes, ellipses, heading levels          | Strings; Studio headings     | 5   | 5   | 10  | 10  | 5   | 90  | 30  | S, O | —                          |

### Group 5 — Optional aesthetic experiments

| ID    | Recommendation                                                       | Where                | V   | U   | T   | E   | R   | C   | P   | Ev   | Flag |
| ----- | -------------------------------------------------------------------- | -------------------- | --- | --- | --- | --- | --- | --- | --- | ---- | ---- |
| AU-62 | A simpler two-series layout, if two becomes the usual state          | Made to order        | 25  | 10  | 15  | 15  | 15  | 60  | 25  | E    | —    |
| AU-63 | Words beside the filter icons on phones, if observation supports it  | Gallery; Studio list | 10  | 25  | 5   | 15  | 10  | 55  | 35  | O, R | —    |
| AU-64 | Small signs of waiting: a slow featured picture, a slow theme change | Home, theme control  | 10  | 20  | 15  | 20  | 15  | 60  | 35  | E    | —    |
| AU-65 | The Studio's order list starts on the first phone screen             | Studio orders        | 25  | 25  | 10  | 20  | 15  | 60  | 25  | O    | —    |

### Group 6 — Larger, to defer

| ID    | Recommendation                                           | Where                   | V   | U   | T   | E   | R   | C   | P   | Ev      | Flag              |
| ----- | -------------------------------------------------------- | ----------------------- | --- | --- | --- | --- | --- | --- | --- | ------- | ----------------- |
| AU-66 | Blur only where there is scenery to blur                 | Exhibition panel        | 0   | 30  | 45  | 35  | 35  | 50  | 30  | O, S, J | —                 |
| AU-67 | A narrower scenery file for narrow windows               | Scenery assets          | 0   | 30  | 40  | 40  | 30  | 55  | 30  | O, J    | —                 |
| AU-68 | Split the two largest Studio screens                     | Studio orders, requests | 0   | 0   | 40  | 45  | 35  | 75  | 20  | S       | —                 |
| AU-69 | What an auction list will need from the exhibition parts | Exhibition components   | 0   | 0   | 30  | 5   | 5   | 80  | —   | S       | — (no change now) |

## 6. Notes on each recommendation

Each note gives the observation and its evidence, the proposal, what it
would bring, what to mind, what it depends on, and how to check it later.
"Report" names the auditor's file under
`storage/app/design-audit/2026-12/` and its finding number.

### Group 1

**AU-01 — Cart edits typed but not saved are left out at Check out.**
_Observed, and the steward re-read the log and source._ On the
browser-testing instance: add a made-to-order piece with a note; in the
cart type a different note and change "How many" from 1 to 3 without
pressing "Save note" or "Update"; press "Check out". The order is for one
piece at one price with the first note. The Check out button posts only
its own form; quantity and note live in each line's local state
(`resources/js/pages/site/cart.tsx:216-227, 267-280`). The note matters
most: it is her instruction to the artist. _Proposal:_ while any line has
an unsaved quantity or note, disable Check out and say why beneath it, in
the page's existing pattern ("You changed “…”. Press Update or Save note
first"); or have Check out send pending edits first. The first is smaller.
_Benefit:_ nobody pays for something other than what was on her screen.
_Mind:_ a "changed" flag lifted from each line. _With:_ `AU-28`, same
component. _Check:_ repeat the steps. Report: `commerce` F1.

**AU-02 — One designed presentation for failure.** `D-163` already
requires a boundary and a presentation for an error in the current page
before launch. The audit found the gap is wider, and saw each case
(emulated, 1366 px):

| What happens                                                        | What is seen today                                                                                                                           |
| ------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- |
| The current page throws while rendering (`D-163`)                   | A blank page in the theme's colour: no header, no footer                                                                                     |
| A visit is answered by a server error                               | The framework's page in a white modal box over the dimmed site                                                                               |
| A public form is sent after the two-hour session                    | "419 Page Expired" in that same box (source only; an expired token is handled only for requests expecting JSON, `bootstrap/app.php:108-120`) |
| The connection fails during a visit or a form                       | Nothing at all; in Site settings "Saving…" turns back into "Not saved yet"                                                                   |
| A page's script cannot be fetched                                   | The link does nothing, twice                                                                                                                 |
| The first document fails (500, 503)                                 | The framework's unthemed page; there is no `resources/views/errors`                                                                          |
| An editor opens an owner-only Studio address; a missing Studio page | "403 \| User does not have the right permissions." and "404 \| Not Found" on a bare page                                                     |
| Too many sign-in tries (429)                                        | The same bare page (already recorded in [usability-observations.md](usability-observations.md))                                              |

_Proposal,_ as the shape of `D-163`'s work: (1) a boundary round the page
inside each layout, so a page that throws keeps header and footer and
shows a themed "Something went wrong on this page" modelled on the
not-found page; (2) listeners for Inertia's `httpException` and
`networkError` that cancel the framework dialog and say, in the site's
alert style or the Studio's message, what happened and what to do; for an
expired form, refresh the token and let her send again with her typing
kept; (3) background visits fail quietly and locally (`AU-03`); (4) static
themed pages for 500 and 503, since no script or session can be assumed;
(5) one refusal page in the Studio's or the sign-in frame for 403, 404,
419 and 429; (6) one reload or a plain line when a page script cannot be
fetched. _Mind:_ the save queue and uploads do not use Inertia and already
speak for themselves; leave them. A 409 version mismatch and redirects
must keep working. The presentation is a design decision the owner should
see. _Check:_ browser tests that force each case, as the auditors'
scripts did. Reports: `source-architecture` 1; `access-states-words` S3;
`studio-operations` F5; `studio-catalog` F12.

**AU-03 — Two requests retry without pause when they fail.** _Emulated,
and the steward re-read both sources._ (a) Gallery: when the next batch
fails, the effect that watches "More pieces" is rebuilt, a new observer
reports the link in view, and the request is sent again at once: about 20
requests and 19 stacked framework dialogs in ten seconds on a server
error; 26 silent requests when offline (`gallery.tsx:145-199`: no
`onError`, no memory of failure). (b) Studio drafts: a save answered with
a status the queue does not name (400, 406, 408, 413, 429…) is classed
`refused`, sets no retry timer and is sent again immediately: about 1,100
requests in ten seconds with instant answers
(`lib/saving/transport.ts:176-187`, `save-queue.ts:82-88, 884-893`). The
likely triggers are a shared host's request filter or a rate limit.
_Proposal:_ (a) after a failed batch stop loading by itself, leave the
link as the way to try again and say so in the status line; (b) treat
`refused` as the queue already treats "stuck": do not send the same values
again until she changes something or presses "Try now". _Benefit:_ a short
outage cannot become a trap for a visitor or a request storm on a shared
host. _Check:_ the queue's own tests plus one browser test each. Report:
`access-states-words` S1, S2.

**AU-04 — The Studio's answer to an action appears off-screen.**
_Observed at 1366×768; the steward opened two of the screenshots._ On
order and request pages every action answers in one box under the page
title while the page keeps its scroll position. Straight after the action
the box was 950 to 1,570 px above the window (Send the quote, Withdraw,
Decline, Close, Save). "Check this payment again" appears to do nothing.
The answers carry instructions she must act on ("The buyer has not been
told; write to them yourself"). _Proposal:_ keep the one inline answer;
after an action, bring it into view and move focus to it (respecting
reduced motion), or render it in the section whose button was pressed. Do
the same for a refusal and a first field in error. _With:_ `AU-06`, so one
rule decides inline answer or message. _Check:_ at 1366×768 and 390, press
each action from its own section. Report: `studio-operations` F1.

**AU-05 — A quote is sent without its amount being read back.**
_Observed._ The dialog says only "Send this quote to the buyer? It is
emailed to … with a link to pay." The form shows no total while it is
written; the sum first appears on the sent quote. This is the one place
she types a price a stranger can pay minutes later. _Proposal:_ name the
piece, price, shipping and total in the dialog, and show a quiet live
"Total the buyer pays" under the two money fields. _Mind:_ format as the
server does. Report: `studio-operations` F3.

**AU-06 — The undo message covers dialog buttons; toasts are small and
brief.** _Observed; the steward opened the screenshot._ The undo message
sets its sentence in a column about 85 px wide, seven lines tall, for 15
seconds. After "Discard changes" then "Move to trash" (an order the editor
forces) it hides "Cancel" entirely. Ordinary toasts are the smallest and
shortest-lived text in the Studio and sit on the buttons just pressed.
_Proposal:_ stack the undo message (sentence on a full line, buttons
beneath), widen it, keep it clear of dialogs, and use the tall offset only
where there is a bottom bar; give toasts body-size text and about eight
seconds. Reports: `studio-catalog` F1; `studio-operations` F7.

**AU-07 — Studio keyboard focus.** _Significant accessibility._
(a) _Observed:_ the sticky save bar hides the focused control: tabbing
down the artwork editor at 1366, 6 of 42 stops were wholly covered, text
fields among them in Site settings (WCAG 2.2 SC 2.4.11). (b) _Observed for
two dialogs, by source for the rest:_ when a confirmation or the thumbnail
editor closes, focus drops to the page body and the next Tab starts from
"Skip to main content", thousands of pixels above her place (SC 2.4.3).
These dialogs are opened by state and have no trigger for Radix to return
to; the rich-text dialogs and the artwork viewer already handle it.
(c) _Observed:_ the Studio's phone menu opens with focus on "Sign out".
_Proposal:_ `scroll-padding` on the Studio's scrolling root for the bar
and the phone header; remember the opener and return focus on close in
`ConfirmDialog`, `DecisionDialog`, the thumbnail editor and the picture
dialog; focus the sheet itself on open, as the public menu does. Small
edits in shared components. _Check:_ the auditors' two scripts, expecting
no covered stop and the opening button after every close. Reports:
`access-states-words` A-1, A-2, A-10b; `studio-catalog` F2.

**AU-08 — A corrected refusal does not clear.** _Observed once, on one
field; the steward opened the screenshot._ On a published piece, empty the
title, press "Save changes" (correctly refused), type the original title
back: the red error and "Couldn't save" remain and both "Discard changes"
and "Save changes" are disabled. On a page, a refused "Put on the site"
keeps its red headline with an empty list after the fix. _Proposal:_ clear
a field's refusal when that field is edited; return the status to "Saved"
when values equal what is stored. _Mind:_ reproduce first on a piece, a
page and a series; confidence is 70 because it was seen once. Report:
`studio-catalog` F5.

**AU-09 — The same action gets the same guard everywhere.** _Observed and
source._ Pieces and series ask before "Take off the site" and "Move to
trash" and confirm afterwards; a page acts on one press, and "Put on the
site" on a page gives no message at all. "Discard this draft" throws away
an unsent quote at once with no undo, and "Remove thumbnail" likewise. A
page on the site has no "View on site". _Proposal:_ pages follow pieces
(the dialog, the closing section, a message after publishing, the link);
discarding a draft quote and removing a thumbnail offer the undo message.
_Depends on_ the owner's choice between "ask first" and "act and offer
undo" (question 7). Reports: `studio-catalog` F4, F13; `studio-operations`
F9.

**AU-10 — Role descriptions say what an administrator can see.**
_Observed._ Inviting or changing a role offers "Administrator: Artwork,
pages, site settings and activity, and looking after editors." An
administrator's menu also has Messages, Orders and Requests, with buyers'
names, addresses and emails. The access looks intended; the sentence the
owner reads when granting it does not mention it. _Proposal:_ say so in
both descriptions. One string each. Report: `studio-operations` F6.

**AU-11 — "Will not be sent" names the exact item and the amount.**
_Observed._ With an original and a print of the same piece in one order,
the dialog asks "Say that “Audit Heron Stone” will not be sent?" and the
history repeats it; the action leads to a refund. The "Mark as sent" tick
boxes already say "(Original)" and "(Print, A4)". _Proposal:_ use that
naming in the dialog and history, and name the amount to refund. Report:
`studio-operations` F4.

**AU-12 — The header navigation wraps between 768 and 900 px.**
_Observed; the steward opened the montage._ At 768 px "Made to order" and
"Artist Bio" break onto two lines and the header grows; with a cart link
it wraps up to 834 px. _Proposal:_ show the row from `lg` (1024 px) and
the menu button below it; `whitespace-nowrap` on the links. Two
breakpoints in `site-nav.tsx` and `site-header.tsx`. _Mind:_ tablets then
use the phone menu (question 12), which makes `AU-49` matter more; the
`site-navigation` spec's tablet project probably expects the row. Report:
`home-chrome` F2.

**AU-13 — Blue hour: three things that nearly disappear.** _Measured by
spot calculation._ (a) **Significant accessibility:** the closed theme
dot is fill `rgb(38,58,82)` on `rgb(30,40,51)`: 1.3:1, with its hairline
rim at 1.5 to 2.2:1 (SC 1.4.11). It is the whole control when closed and
the way out of the dark theme. This answers the question left open in
`D-225`. _Proposal:_ keep the swatch and "no ring"; in the dark scheme
only, draw the rim at about `foreground/70`. The owner should see it.
(b) The current navigation item sits on its gold aura at 4.15 to 4.43:1,
the only text below 4.5:1 in about 2,980 runs measured; ease the dark
aura slightly. (c) The page-load line is a fixed grey at about 2.25:1 on
blue hour; draw it in `--primary`, which also closes the known colour
literal in `app.tsx`. Reports: `home-chrome` F4; `access-states-words`
A-3, A-10a, S6.

**AU-14 — An empty filtered gallery offers "Earlier pieces".** _Observed
on a real address; source re-read._ With nothing shown, `firstPage` works
out to 2 (`gallery.tsx:98-107`), so the link is drawn and leads back to
the same empty page. Reached by a kept or shared address, or when the last
matching piece sells. _Proposal:_ show the link only when pieces are
shown. One condition. Reports: `gallery-exhibition` F1;
`access-states-words` S7.

**AU-15 — The "confirming" order page serves two opposite situations.**
_Observed with the fake gateway only._ A buyer who has just paid, whose
confirmation lags, is shown "Go to the payment page" and "Cancel this
order"; a buyer who left without paying sees a title implying she paid.
The return address after payment is the plain order page, so the page
cannot tell them apart. _Proposal:_ mark the return from a completed
payment (a flag that grants nothing; state still comes from the server)
and show two screens, each true; look at once instead of after two
seconds. _Mind:_ settle this when the real payment adapter is verified;
how often the window is seen with the real provider is unknown (question
14). Report: `commerce` F3.

**AU-16 — Check the eight unverified commits before building on them.**
Not a design recommendation, and the most important sequencing fact in
this audit: `a094f40` to `959d413` have never been through the linter, the
type-checker or a test, at the owner's instruction, and everything in the
proposed batches would be built on them. A close reading of the three
newest components found no definite error, and six low-confidence
candidates; the first is worth guarding whatever the tools say:
`tile-photos.tsx:889-892` reads `slides[shown]` with an index that can
outlive the list it indexed, so a tile given fewer photographs between a
visitor's batches would throw, and with no boundary (`AU-02`) the page
would go blank. The test definitions changed and never run are listed in
[project-status.md](project-status.md). **Needs the owner's word.**
Report: `source-architecture` 12.

> **Since (10 December 2026).** The owner gave his word and the checks
> were run: see "Baseline verification" in
> [project-status.md](project-status.md). They found one real layout
> defect and several outdated test definitions, all corrected, and
> nothing in the three newest components. The `slides[shown]` guard was
> not added; it remains a proposal.

**AU-17 — Catalog content before the site is public.** _Observed; the
steward opened one page._ Photograph labels are shown publicly as
captions, and many are working words: "Alternate view" on 24 photographs,
"Scale context" on 10, "Screenshot" on 2, also "Crop", "Process front".
One piece's only photograph is a phone-app screenshot with the app's text
in it. Most stone photographs are a small stone in a large field of cloth;
the two pieces with an authored thumbnail are visibly the strongest tiles.
No piece has a medium, year, size or description; the three featured
descriptions are the steward's samples (`D-230`). The one made-to-order
series calls itself a sample. The pieces that stand for each collection on
Home are simply the first in the list. _Proposal, no code:_ a pass over
labels (rewrite for visitors or clear them); replace or withdraw
screenshots; author thumbnails, starting with the first gallery pages and
the three collection covers; sizes and medium at least for pieces on sale.
_Effort is the artist's time._ One product question follows (question 10).
Report: `gallery-exhibition` F13.

### Group 2

**AU-18 — Sign-in.** _Observed._ Tab order is Email, Password, Sign in,
"Forgot your password?", the site name, then "Sign in with a passkey" last
though it is first on the page; "Show password" cannot be reached by
keyboard (SC 2.1.1 for that control); arriving from a set-up link, the
message is small print under the button. _Proposal:_ remove the leftover
positive `tabIndex` values, give the eye a tab stop, wrap the card in
`<main>`, show the arrival message above the form. Reports:
`studio-operations` F12; `access-states-words` A-8.

**AU-19 — "More from …" becomes the piece's neighbours.** _Observed
across all 142 pages; source re-read._ `PublicCatalog::related()` returns
the first four pieces of the collection, so 102 of 106 stone pages offer
the same four, only 15 of 142 pieces are ever offered from another piece's
page, and there is no previous or next. _Proposal:_ the next four pieces
after this one in the gallery's order within its collection, wrapping at
the end. Same heading, same tiles. One query. _Benefit:_ the page stops
ending in a dead strip, and following it walks the collection. Report:
`gallery-exhibition` F8.

**AU-20 — Zoom opens on the middle of the photograph.** _Observed; the
steward opened the phone screenshot._ The dialog opens at the picture's
top-left, which on a phone is plain cloth, with nothing to say scroll.
_Proposal:_ set the scroll to the middle once the image has its size; let
the title wrap. Report: `gallery-exhibition` F11.

**AU-21 — A drag is never a click.** _Observed._ On a tile with several
photographs the click that ends a drag is swallowed; on the 80 tiles with
one photograph a sideways mouse drag opens the piece. This answers the
question left open in `docs/motion.md`. _Proposal:_ the same 10 px rule
for single-photograph tiles; no animation or message. Report:
`gallery-exhibition` F10.

**AU-22 — The hero tagline.** _Observed at 360, 390 and 768 in the light
themes._ "Tiny treasures • Gathered wonders • Wild enchantment" breaks
inside a phrase. _Proposal:_ each phrase unbreakable; where three do not
fit a line, stack them without the bullets. The words stay as approved
(`D-216`). Report: `home-chrome` F3.

**AU-23 — "Turn it over".** _Observed._ With room for both faces the
"Front" and "Reverse" labels vanish and the two photographs read as two
stones. _Proposal:_ the same labels under each photograph. Report:
`home-chrome` F6.

**AU-24 — The Studio sidebar.** _Measured by two auditors; visible in
screenshots the steward opened._ For an owner or administrator at
1366×768, "My account" starts at y=767, "View the site" and "Sign out"
below it; the column scrolls on its own with nothing to show it.
_Proposal:_ pin the foot and let only the menu scroll, or tighten rows on
short windows; open "View the site" in a new tab as "View on site" does.
Reports: `studio-operations` F2; `studio-catalog` F8.

**AU-25 — The thumbnail editor.** _Observed; the steward opened the
screenshot._ At 1366×768 the window shows 732 of 1,128 px: Mask, the
exact numbers, Reset, Cancel and "Use this thumbnail" are below the fold
with no cue; choosing Oval scrolls the preview away; Escape discards a
crop without asking though a press outside is deliberately harmless.
_Proposal:_ fix the footer and let only the body scroll (this alone is
small); limit the photo pane so Shape and Mask fit the first screen; put
the exact numbers behind a disclosure; make Escape ask or do nothing after
a change. _Mind:_ the photograph must stay whole. Report: `studio-catalog`
F3.

**AU-26 — Upload progress.** _Observed._ At 1366×768 the drop zone fills
the screen and the "Sending…" tiles appear below the fold; the only change
in view is "Saving…" in the bar. _Proposal:_ a line inside the drop zone
while anything is in flight, announced politely, and bring the first new
tile into view once. Report: `studio-catalog` F6.

**AU-27 — The action bar on a phone.** _Observed._ Three rows, two of
them disabled buttons, about 190 px always; and the status reads as two
sentences with no punctuation between ("Not saved yet Your changes
aren't…"). _Proposal:_ show only the status while nothing is unsaved; two
buttons side by side with a change; a full stop or a line break. Report:
`studio-catalog` F7.

**AU-28 — The cart's quantity field.** _Observed and emulated._ A refused
or failed quantity stays in the field after its error has gone; the stated
range ("from 1 to 20") ignores stock; the stock message appears in a
different place and the field is not marked invalid. _Proposal:_ put the
saved quantity back whenever the server did not accept a new one; give the
field its real ceiling; tie the message to the field; announce a
successful change. Reports: `commerce` F2; `access-states-words` S4,
A-10f.

**AU-29 — After paying.** _Observed._ Paid, sent and cancelled order
pages end with "Go to the gallery" only; the contact link appears only in
the needs-attention state; the page shows her email address without saying
a confirmation was sent; the country prints as "US"; an order begun from a
quote says "Back to your cart" and has no way back to the quote.
_Proposal:_ one quiet "Something not right? Write to Cornelia." on every
state; a sentence about the email on the paid state; "United States";
"Back to your quote" for a quote's order. Report: `commerce` F4, F6.

**AU-30 — The cart's notices.** _Observed._ "See that order · Cancel that
order" are two identical inline links 25 to 31 px tall on a phone, and
cancel acts at once though the order page asks first; after a lapsed
payment page the cart invites her to check out again and then refuses for
ten minutes. _Proposal:_ a 44 px button for "See that order", the existing
inline confirmation for cancel, and the wait named in the first notice.
_With_ the owner's outstanding review of cart wording. Report: `commerce`
F7, F9.

**AU-31 — "This is being sent".** _Observed._ Public forms change their
button to "Sending…"; "Add to cart", "Update", "Check out" and "Go to the
payment page" only dim. In the Studio "Move to trash" closes its dialog
and shows nothing while it waits. _Proposal:_ the forms' pattern on the
buying buttons, keeping their width; keep the trash dialog open with its
button disabled until answered (`ConfirmDialog` already has `processing`).
Report: `access-states-words` S5.

**AU-32 — Preload the hero scenery.** _Observed on the stale compiled
build, where pages draw in the browser as the host's will._ The hero was
the largest paint on all 24 loads measured, and in a compiled build its
request started only when the last script had finished: `app.blade.php`
has no image preload. _Proposal:_ one `<link rel="preload" as="image">`
for the theme's `hero.webp` on pages with a hero. _Check:_ in a compiled
build the hero request starts before the entry script ends. Report:
`source-architecture` 2.

**AU-33 — `sizes`.** _Measured on the development site; source re-read._
Exact from 360 to 1440, but uncapped above the panel's 88rem: at 1920,
23 of 24 gallery pictures fetched the 1,200-pixel file (about 122 KB on
average) where the 480-pixel one (about 25 KB) covers the 386-pixel
place. Made to order's one- and two-series lists have the cap; the shared
list lacks it. Home's category cards and "Turn it over" overstate by 1.2
to 2.9 times. _Proposal:_ a first, fixed entry in `exhibitionTileSizes`;
restate the two home values; extend the existing test to one window wider
than the panel. Report: `source-architecture` 3.

**AU-34 — Studio parts of the shell on public pages.** _Observed._ Every
public page carries the toast host as a landmark "Notifications alt+T",
and every first-time visitor is given a 365-day `appearance` cookie the
public site ignores. _Proposal:_ mount the toaster in the Studio and
sign-in layouts; skip the appearance write on themed pages. _Mind:_ first
confirm no public controller flashes a toast. Reports:
`source-architecture` 4; `access-states-words` A-10d.

**AU-35 — The gallery's next batch.** _Observed on desktop._ The watch
starts 600 px ahead whatever the window's height, so at a brisk scroll the
footer comes into view and is pushed out again at each batch. _Proposal:_
a look-ahead of about one and a half windows. Adds to a known item.
Report: `source-architecture` 5.

**AU-36 — A quiet "by request" note.** _The owner asked for this to be
considered._ On the series page the two ways of buying are clear; on the
list they are indistinguishable (both read "From $30"), and a requested
series with no price shows nothing under its title. The card carries no
`byRequest` field. _Proposal:_ in the price line, in the manner of the
gallery's flags: "From $30 · by request"; "Price by request" when there is
none; nothing for a series bought directly; nothing with the shop off. The
note belongs in `SeriesPrice`, passed as content, so the tile still knows
no price (`D-231`). _Mind:_ the page's own sentence says every piece is
made "when you ask for one", so the words deserve a moment (question 4).
Report: `gallery-exhibition` F5.

**AU-37 — Four faint focus rings.** _Measured._ Commissions radios 2.3:1;
Studio checkboxes and radios 1.6 to 2.8:1; the rich-text frame 1.9 to
2.7:1; tile dots in blue hour 1.5 to 2.4:1, where a theme colour is the
wrong choice against a photograph. _Proposal:_ the site's standard ring on
the first three; the dot's own colour pair for the fourth (show the owner,
`D-223`). Report: `access-states-words` A-5.

**AU-38 — A long word in a title.** _Emulated._ A 14-letter word makes the
artwork page scroll sideways at 320 px; the longest today is 11 letters.
_Proposal:_ `overflow-wrap: anywhere` on display headings and the
breadcrumb. No effect on any current title. Report: `access-states-words`
A-7.

**AU-39 — Wording corrections.** Mostly from source. The ones worth
doing:

| Now                                                                                     | Proposed                                                  |
| --------------------------------------------------------------------------------------- | --------------------------------------------------------- |
| The quote's email is called an "invitation" in the Studio                               | "quote email", or simply "the quote"                      |
| One person is "the buyer", "the requester" and "they" on one request screen             | One word (question 15)                                    |
| The "Never paid" tab lists orders labelled "Not completed"                              | One name                                                  |
| A needs-attention order's own page says "Open it to see what happened"                  | "Read the panel below and follow its steps."              |
| The same order: "Not paid yet. Nothing to send." beside "the provider took $96.00"      | "Not marked as paid."                                     |
| "Refund $45.00…" followed by "Everything has been sent."                                | "Everything else has been sent."                          |
| "Go on to payment" (quote) and "Go to the payment page" (order)                         | The second on both                                        |
| "Answer by email" (Messages) and "Reply by email" (Orders, Requests)                    | "Reply by email"                                          |
| "Switch theme" (logo) and "Change theme" (footer); the logo's purpose only in a `title` | "Change theme", in the accessible name too                |
| "See it on the site" (series) and "View on site" (artwork, `D-222`)                     | "View on site"                                            |
| "Restore", "Put back" and "Bring back" for the same act                                 | "Restore"; "Put back" also collides with publishing       |
| "The system" (Activity) and "The site" (histories)                                      | "The site"                                                |
| "Take off the site", "Hide it", "Move to trash" open a dialog without "…"               | Add "…", as every other asking button has                 |
| Validation names columns ("the medium", "the short description")                        | The label she sees ("Made with", "the sentence about it") |
| Theme descriptions end "Lora and Mulish." in Site settings                              | Drop the typefaces there (question 16)                    |
| Drop zone "up to 26 MB"; refusal "up to 25 MB" (known)                                  | One figure                                                |
| "Featured on homepage" beside "home page" in its own hint                               | The owner's label (`D-228`); his call                     |

Several strings are asserted by test definitions, which must change with
them. Reports: `access-states-words` W-1 to W-4, W-6; `studio-operations`
F10; `commerce` F12; `studio-catalog` F13.

**AU-40 — Studio lists.** _Observed._ A long row pushes its status label
under the text, so labels sit in two places in one list (`ItemListRow`);
the Artwork Trash is reachable only inside an icon-only menu, where Pages
and Made to order have a labelled link; Messages has no "Copy the email
address" though Orders and Requests do, and every reply depends on a
`mailto:` link (question 13). _Proposal:_ let the text block take the
remaining width; a "Trash (n pieces)" link under the Artwork list; the
copy button. Reports: `studio-operations` F8, F11; `studio-catalog` F10.

### Group 3

**AU-41 — Adaptive footer scenery.** See [section 7](#7-adaptive-footer-scenery-the-owners-requirement).

**AU-42 — The featured panel below the desktop layout.** _The owner
asked: is the fixed height right, and would adaptive dimensions help?_
Inspected with the three real pieces and with emulated sets.

- With today's three pieces, all portrait, the fixed stage is acceptable:
  at most 69 px empty above and below at 390 px.
- They are not typical. Of 142 covers, 105 are landscape, 13 square and 24
  portrait. The stage is as tall as the tallest featured piece needs, so
  a landscape stone beside a portrait piece floats in 164 px of empty
  panel above and below at 390 px (199 px for a very wide one), in a panel
  1,031 px tall (the steward opened this montage).
- On a phone the picker and the picture never share a screen: 986 px from
  the top of the stage to the foot of the picker at 390×844. A tap on a
  chip can change the picture out of sight.
- From 1024 px up nothing needs to change.

An adaptive stage was mocked in the browser. The composition is plainly
better; the cost is movement, up to about 510 px with a mixed set. Where
the picker stands decides whether that is acceptable. **With the picker
left at the bottom, the control would move from under the thumb on every
press: not recommended in any form.** With the picker above the picture it
stays put and all movement happens below what is being looked at.

_Proposal, below `lg` only:_ **Step 1:** put the picker directly under
"Featured", above the picture, and let each piece's words take their own
height. Picker and whole picture then fit one phone screen and the control
never moves. **Step 2, only after the owner has seen step 1 on a real
phone:** let the stage take the shown piece's height, with one eased
transition of height (the existing slow duration), a floor of about three
quarters of the stage's width and today's ceiling, nothing under reduced
motion. _If the owner prefers the picker where it is, leave the stage as
it is;_ a sentence in the Studio's hint ("pieces of a similar shape sit
best together") is then the whole remedy. _Mind:_ step 1 amends `D-229`
("below the desktop layout the order is picture, words, picker"), which is
the owner's; settle one DOM order that puts the picker first on both
layouts, so reading order and visual order agree. _Check:_ a real phone
with a mixed set, pressed slowly and quickly; reduced motion; a screen
reader reading the change. Report: `home-chrome` F1.

**AU-43 — Made to order with nothing public.** _The owner asked for an
empty state instead of a 404 when the feature is enabled, keeping today's
behaviour when it is explicitly disabled (`D-234`)._ What happens today
(source re-read): there is no switch for made to order. The page and its
menu link both follow one fact, "a published series with a public
photograph exists"; with none, the link is absent and the controller
answers not-found before the page's existing empty branch can render
(`MadeToOrderController.php:42-46`, recorded as a steward's detail in
`D-232`). So "enabled but empty" and "explicitly disabled" cannot be told
apart yet. _Proposal:_

1. _The rule._ A Site setting "Made to order" beside "Commissions", on by
   default. Off: not found and no link, as today. On with nothing public:
   the page answers with the empty state. Keep the menu link tied to "has
   something to show", so the menu never leads to an empty room; the empty
   state then serves old links, bookmarks and search results. (Treating
   "any series exists in the Studio" as enabled is cheaper, but a draft
   would then change the public site; not recommended.)
2. _The state._ Keep the title and the intro sentence, so the page still
   says what made to order is; one sentence at lead size ("Nothing is
   being made to order just now."); two quiet links, the gallery and
   commissions when they are on (contact when not); the same minimum
   presence as the single-series layout. No illustration, no icon.
3. _A reusable part._ Justified, but small and for page-level emptiness
   only: an `ExhibitionEmpty` (a sentence and up to two links, words from
   the page) used by made to order, a gallery with no pieces at all, and
   one day an auction list with no auction. **The filtered gallery keeps
   its status line**: "No pieces match this choice" is a transient answer
   to a choice, and `ExhibitionStatus` is right for it.

_Mind:_ the setting touches the Studio's Site settings and the sitemap;
an empty page should probably not be indexed. _Depends on_ question 3.
Report: `gallery-exhibition` F3, F4; `source-architecture` 11.

_The compositions, also asked about:_ one series and three or more need no
change. Two is acceptable and is the least resolved (a short wide panel,
the sentence squeezed into a narrow column); see `AU-62`, to be built only
if two becomes the usual state.

**AU-44 — Phone grids.** _Observed and emulated._ `D-045` says the phone
gallery has two columns; at 360 px it has one (the container is 302 px,
under the 20rem threshold) and at 390 px two, where a 19 px title runs to
three lines under a 135 px picture on 14 of the first 24 tiles. A series
tile, which also carries a summary, becomes a ribbon in two columns.
_Proposal:_ decide the phone rule on purpose (two columns from 360 for the
gallery is the auditor's lean: 142 pieces in one column is about 40,000 px
of scrolling); a quieter title step in narrow tiles, by container query,
never truncated; one column for made to order on phones. _Depends on_
question 11. Report: `gallery-exhibition` F2, F7.

**AU-45 — A measure on wide screens.** _Observed._ The header is held to
104rem and the exhibition panel to 88rem; artwork and series pages have no
maximum. At 1920 the logo starts at 128 px and the breadcrumb at 80; at
3440 the logo is at 888 px, the breadcrumb at 80, and the words begin
2,017 px from the left. _Proposal:_ hold breadcrumb, article and related
strip to the header's measure. Nothing changes below about 1700 px. _With_
`AU-58` if a shared page frame is made. Report: `gallery-exhibition` F9.

**AU-46 — The artwork page, five small things.** _Observed._ The
collection is named three times in the first view (the "Collection" row
could go; taste); the related strip is ragged when one title wraps (align
the pictures' lower edges); a 72 px blank band between "Buy a print" and
the details; "View 1 · view 1 of 4" when a photograph has no label; four
view thumbnails wrap three and one on a phone. Report: `gallery-exhibition`
F12.

**AU-47 — "Find your way in".** _Observed; the steward opened the
screenshot._ Whole rectangular snapshots lie across the pebble shapes with
their corners past the outline; the pebble ends up neither frame nor
ground. The weakest composition on Home, and the one place where the
approved idea and the real material disagree. _Proposal, cheapest first:_
(1) content only: an authored thumbnail with the oval mask for the three
pieces that lead their collections (with `AU-17`); (2) when a picture is
not masked, the tile's corner radius and a larger inset so the pebble
shows all round; (3) balanced names and counts on a common line. No
cropping. A chosen cover per collection in the Studio would be the durable
answer and is larger; not proposed for launch. Report: `home-chrome` F5.

**AU-48 — The price in cart and order lines.** _Observed._ Title and
price share a wrapping row, so prices zigzag down the list; line titles
are serif in the cart and sans on the order; made-to-order order lines
have an empty picture box (`D-190`). _Proposal:_ a right column for the
price that never wraps; one title treatment; for lines with no picture,
start the text at the left edge or revisit `D-190`. Reports: `commerce`
F8; `studio-operations` F14.

**AU-49 — The cart on phones.** _Emulated._ With things in the cart the
phone header is unchanged; "Cart (2)" is the seventh link inside the menu
(`D-216` does not speak of the phone). _Proposal:_ the same words, in the
navigation's type, left of the menu button. _Mind:_ matters more if
`AU-12` gives tablets the phone header. Report: `home-chrome` F7.

**AU-50 — Site settings.** _Observed and source._ One page 7,202 px tall
on a laptop, with two saving rules (the first four sections wait for Save;
Collections and Subjects act at once), "Save" where every editor says
"Save changes", and in production no way to try a look before choosing it
for everyone ("See it on the site" shows only outside production).
_Proposal:_ a row of jump links; a rule between the two saving regimes;
the editors' wording; one sentence telling her how to see a look first
(question 9). Report: `studio-catalog` F9.

**AU-51 — One list when publishing is refused.** _Observed._ On "Check
and finish" a refused "Put on the site" adds a second, red list under the
existing "Before it can go on the site" box: the same five things in a
different order, the photo lines unnumbered. _Proposal:_ turn the existing
box into the alert and add only what it lacks; put it above the picture.
Applies to series too. Report: `studio-catalog` F11.

**AU-52 — Customer emails.** _Two rendered, six read._ Well worded, in
the framework's stock grey-and-black template with "All rights reserved".
The quote email asks for money by a link; the more it looks like her, the
less it looks like phishing. _Proposal:_ the lightest dressing (her name
as the header, the default theme's paper and button colours, her name and
address in the foot). Separately, treat a missing contact address as a
configuration error for the shop, so "reply to this email" always works
(question 13). _Mind:_ email colours live outside the token system and
want a note saying so. Report: `commerce` F11.

**AU-53 — Three edge states of the shop.** (a) _Observed:_ with the shop
off, a series page still says "Choose a style" with nothing to do with the
choice; label the chips as views and offer "Ask about this series".
(b) _Observed:_ "Cancel this order…" is offered on an order whose payment
does not add up and is then, correctly, refused; say why instead of
offering it. (c) _Source, conditional:_ the cart's "Total" says nothing
about tax while the quote page does; no change while the tax strategy is
`none`, a correction if `gateway` is chosen (`D-168`). Reports: `commerce`
F5, F10; `studio-operations` F13.

**AU-54 — Keyboard focus in the navigation; forced colours.** _Observed._
A focused navigation link shows only the hover rail the owner approved
(`D-212`); it meets the criterion and is the one place a sighted keyboard
user has to look for focus. _Proposal:_ keep the rail and add the standard
ring on keyboard focus only (question 17). In forced-colours mode the
theme pill becomes five identical circles and the filled button loses its
edge; `forced-color-adjust` on the swatches and a transparent border on
the filled variant. Report: `access-states-words` A-6, A-9.

**AU-55 — One speaker.** _Source._ The public site speaks of "Cornelia"
almost everywhere, of "we" where something has gone wrong, and of nobody
on Contact; the Studio says "the studio" or "the site" except two "We
could not confirm" lines. Probably deliberate in part. _Proposal:_ after
the owner's answer (question 15), one rule and about ten strings. Report:
`access-states-words` W-5.

### Group 4

**AU-56 — Ids under reduced motion.** _Traced._ The hydration warning
recorded as "seen and not looked into" has a cause:
`motion/page-transition.tsx:380-386` renders `AnimatePresence` on the
server but not in the browser under reduced motion, and its wrapper calls
`useId`, so every id beneath shifts. _Observed effects:_ an opened gallery
filter menu loses its accessible name, and "Buy a print" has a dangling
`aria-controls`. Nothing visible changes. _Proposal:_ the same tree in
both cases. _Mind:_ the page transition is delicate; it only matters where
pages are rendered on the server, so it is a launch item only if server
rendering ships (question 18). Report: `access-states-words` A-4.

**AU-57 — Dead code.** _By import scan._ Never imported: two components,
five shadcn primitives (355 lines), a hook, two auth layouts, the
`components/site` barrel that `docs/components.md` tells readers to use.
The scenery's `'gallery'` variant has no caller and eight selectors exist
only for it; chart tokens are defined three times and used nowhere.
_Proposal:_ remove in one commit, with the linter as the check. Report:
`source-architecture` 8.

**AU-58 — Shared parts.** _Source._ The plain content page's frame and
heading are written out verbatim in eight public pages and the breadcrumb
in three; the Studio defines the same `Section` in two screens, and its
collections and subjects sections are near twins (about 214 of 1,100
lines differ). _Proposal:_ a small page frame and a breadcrumb in
`components/site`; share `Section`; extract what the twins share when
either is next changed. Nothing more general. Report: `source-architecture`
9, 10.

**AU-59 — The navigation's timings.** _Source._ The navigation rail runs
its own spring (220 and 24 against the tokens' 260 and 30) and literal
durations; the theme cross-fade is a literal 320 ms. The look is approved
and not in question; the documents say timing never comes from a number in
a component. _Proposal:_ name the values beside the motion tokens, or
record the navigation as a deliberate exception. Report:
`source-architecture` 7.

**AU-60 — Documents.** _Source._ `docs/theming.md` names a 2600 px gallery
threshold the stylesheet does not have, says reduced motion spares the
Studio, and says a theme change is a full page load; `docs/components.md`
points at an unused barrel and a scenery variant with no caller;
`docs/motion.md` does not list the View Transition API the theme switch
uses; two code comments say "three themes" and "full page load"; her guide
says "three looks" and "Exact size". Reports: `source-architecture` 13;
`footer-scenery` 4; `studio-catalog` F13.

**AU-61 — Mechanical polish.** About 8 of 56 user-facing strings use a
straight apostrophe, sometimes in twin sentences; one "..." among "…";
Studio editor headings jump from `h2` to `h4`. Settle when those files are
next touched. Report: `access-states-words` W-7, A-10c.

### Group 5

**AU-62 — Two series.** If two is the usual state for long, the
arrangement used below 1280 px (words on top, two tiles beneath) would
hold at every width. Not before two series is real.

**AU-63 — Words beside filter icons.** The layers and tag icons are not
self-evident and a tooltip never shows on touch. `D-218` approves the
compact menus, and whether the Studio's need labels is already a pending
decision. Judge both in the usability exercise; do nothing speculatively.

**AU-64 — Small signs of waiting.** A slow featured picture leaves the old
piece showing with nothing to say a change is coming; a slow theme change
gives no sign, and a failed one reloads away a half-written form. Ease the
picture's opacity and mark the region busy; mark the chosen dot at once;
skip the reload when a form holds typed text.

**AU-65 — The order list on a phone.** The first order row starts below
the first screen at 390×844. Comfort, not a defect.

### Group 6

**AU-66 — Blur.** The exhibition panel blurs its whole length (3,285 px at
first load at 1920, growing with each batch) though scenery lies behind
only about the top 1,070 px. Confine it only if a real device shows the
cost; already recorded as the owner's to judge.

**AU-67 — Scenery weight on phones.** One 2,424-pixel file per scenery; a
390 px phone shows about 22% of what it downloads (603 KB for hero and
shore on a short page). A centre-cut file for narrow windows would draw
identically. Ten more files; only if phone weight is judged a problem.

**AU-68 — Large Studio screens.** `OrderShow` is about 975 lines in one
component and `RequestShow` about 850. Leave until they next need real
work.

**AU-69 — What an auction list will need.** No change now; recorded so
that nothing built meanwhile has to be undone. The exhibition parts cannot
today give: (1) a place in a tile for a control outside the link (a tile's
content sits inside the link); (2) a place over the picture for a state;
(3) content in a tile that changes by itself and is announced sensibly;
(4) tiles whose height changes after placement without the list jumping;
(5) ordering by something other than the list's own order, which the page
would do. Report: `source-architecture` 11.

## 7. Adaptive footer scenery: the owner's requirement

`AU-41`, decided by the owner on 10 December 2026 (`D-233`): the footer's
scenery should adapt to the page's composition. Keep it when there is no
header scenery, whatever the content's length. When both are configured,
suppress it where too little content or separation makes the two paintings
look stacked; keep it where separation is sufficient. Always keep the
footer's links and theme picker. Respect a page that disables scenery. To
be a shared capability of the scenery and layout, not page exceptions;
measured from rendered geometry including the fades; steady under resize,
filtering, late content and navigation; no circular measurement, no
oscillation, no flicker, no needless empty space, nothing measured on
scroll. The quiet and shoreline treatments stay.

This section evaluates the approach. **It is not built.**

> **Revised direction, 10 December 2026 (after the audit was delivered).**
> The owner has reconsidered the general-purpose page measurement
> recommended in 7.4 and 7.5. His preference is now to explore a
> lightweight, optional capability within the shared exhibition
> composition, using displayed item counts, configurable thresholds and
> responsive CSS rather than measuring rendered page heights. It is
> conditional on implementation simplicity and visual quality, and he is
> willing to drop it if it brings disproportionate complexity. Nothing
> below has been redesigned to match: sections 7.3 to 7.5 stand as the
> audit's evaluation of the earlier approach, and the details are to be
> settled when the audit is reviewed (`D-233`).

### 7.1 What is there today

| Concern                         | Owner                                                                                                                                                                              | Reference                                                          |
| ------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------ |
| Which pages have header scenery | The page: `SceneryHero` (Home) or `ExhibitionPage` (gallery, made to order) renders a hero stage                                                                                   | `pages/site/home.tsx`, `components/exhibition/exhibition-page.tsx` |
| The footer's register           | `SiteLayout`: `footerScenery ?? (header === 'solid' ? 'quiet' : 'shoreline')`. **There is no way to say "none"**                                                                   | `layouts/site-layout.tsx:90-93`                                    |
| The footer's box                | `SiteFooter`: shoreline `min-h-[clamp(19rem,26vw,27rem)]`, quiet `min-h-[clamp(13.5rem,16vw,17.5rem)]`; links, theme dot and copyright in a column of their own, outside the stage | `components/site/site-footer.tsx:52-62`                            |
| The painting, fades, ultrawide  | `SceneryStage` and the `.scenery-stage` rules                                                                                                                                      | `scenery-stage.tsx`, `app.css` from line 341                       |
| The page shell                  | header, `<main class="flex-1">`, footer in a column of `min-h-svh`; a short page's `main` stretches                                                                                | `site-layout.tsx:59-82`                                            |
| A page's own height             | `[data-page-transitions]`, a block inside `main` that keeps its natural height                                                                                                     | `motion/page-transition.tsx:373`                                   |

Geometry at a 16 px root: the hero's box is `clamp(34rem, 54vw, 56rem)`
tall (544 px up to 1007 wide, 896 px from 1659); with the extended fade
the stage is 11rem taller and its alpha reaches zero 10rem below the box.
The shoreline footer's painting begins to show about 4.4% of its height
below the footer's top. `ExhibitionPage` reserves the fade's 11rem so a
footer never starts inside it; `SceneryHero` reserves nothing.

### 7.2 What was measured

Fourteen page states at thirteen window sizes in morning-mist (182 rows),
with the other four themes spot-checked (their geometry is identical), and
emulated lengths to find where the impression changes.

- **The problem is real and confined to short scenery pages.** On made to
  order, and on the gallery filtered to 0, 1 or 3 results, the footer
  painting begins 37 to 46 px after the header's fade reaches zero at 11
  of 13 sizes. By eye it reads as two lakes one on top of the other in all
  five themes (the steward opened the 1440×900 page).
- **Home and the full gallery are never affected** (clear bands of 1,870
  to 6,277 px).
- **Pages without header scenery already do what is asked**: the quiet
  footer shows at every size, and on pages shorter than the window sits at
  the window's foot. No change there.
- By eye, the impression changes when the bare page between the two
  paintings is somewhere between 28% and 33% of the window's height. One
  case argues for an exception: at 1024×1366 a short page fits the window,
  the footer is pinned to its foot with 365 px of mist between, and the
  two paintings bracket the page; suppressing there leaves a void.

### 7.3 A rule with no page names in it

In words: **drop the footer painting when the stretch of bare page between
the end of the header's fade and the start of the footer painting would be
shorter than about a third of the window, unless that stretch is already
taller than the footer painting itself.**

```
V         = the small viewport height (100svh)
Hend      = where the header scenery's alpha reaches zero
C         = the bottom of the page's natural content (not of <main>)
F, m, p   = the configured footer scenery's height, its top margin, and
            the fraction of F at which its painting begins to show
footerTop = max(C + m, V − F)       where the scenic footer WOULD sit
B         = footerTop + p·F − Hend  the clear band
T         = min( max(12rem, 0.30·V), F )

suppress when B < T;  restore only when B > T + 3rem
```

The geometry is measured. **The 0.30 and the cap are one viewer's eye on
about ten cases in two themes; the owner should look before they are
fixed** (question 1), and they should be tokens. What the rule would
change today: made to order with one series loses its footer painting at
every measured size but 768×1024 and 1024×1366; the gallery with 0 or 1
result at every size but 1024×1366; with 3 or 4 results at most desktop
sizes; Home, the full gallery and every solid-header page, never.

### 7.4 Three approaches

| Requirement                                              | Pure CSS                                                                                   | Measured, held in React state                                                                             | Hybrid: script measures, CSS presents                                                 |
| -------------------------------------------------------- | ------------------------------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------- |
| Compare rendered content with scenery geometry and fades | **Cannot**: nothing in CSS compares where content ends with where a fade ends              | Yes                                                                                                       | Yes                                                                                   |
| No header scenery: always keep                           | Possible                                                                                   | Yes                                                                                                       | Yes                                                                                   |
| Suppress when close, keep when separated                 | Only by proxy (counting tiles per page, or a scroll timeline that changes while scrolling) | Yes                                                                                                       | Yes                                                                                   |
| Shared capability, no page exceptions                    | Proxies are per page                                                                       | Yes                                                                                                       | Yes                                                                                   |
| Filtering, late content, expandable content              | No                                                                                         | One observer                                                                                              | One observer                                                                          |
| No circular measurement or oscillation                   | Scroll-driven versions are circular by nature                                              | Achievable                                                                                                | Achievable                                                                            |
| No visible flicker                                       | —                                                                                          | At risk: a state update from an observer can paint a frame late, and swapping the prop remounts the stage | One attribute written in the observer's callback, before paint (to be proved on film) |
| No needless empty space                                  | Cannot give the height back                                                                | Yes                                                                                                       | Yes                                                                                   |
| Nothing measured on scroll                               | A scroll timeline is a scroll dependency                                                   | Yes                                                                                                       | Yes                                                                                   |
| Cost                                                     | Small, and does not meet the requirement                                                   | A re-render per change                                                                                    | No re-render                                                                          |

**Recommended: the hybrid.**

### 7.5 Its shape

- **Where it lives.** `SiteLayout` already owns the footer's register, so
  the capability belongs there: a pure function (inputs to `shown` or
  `plain`, with the hysteresis) in `resources/js/lib/`, testable with a
  table of numbers; a hook used once by `SiteLayout`; the presentation in
  `SiteFooter` and `app.css`, keyed on an attribute.
- **How "no header scenery" is known.** Structurally: a header-scenery
  stage registers itself with a small context the layout provides, and
  withdraws when its page is leaving. An empty registry means the hook
  does nothing and the configured footer shows. That is the owner's first
  sentence, by construction.
- **How a page switches footer scenery off.** Extend the existing prop:
  `footerScenery?: 'shoreline' | 'quiet' | 'none'`. `'none'` renders the
  same plain footer as suppression: one look, two causes. No page uses it
  today.
- **What is observed.** One `ResizeObserver`, four targets, no window or
  scroll listeners: the page's natural-height holder; the registered
  stage; a hidden probe of `100svh` (the small viewport, so a phone's
  address bar sliding does not fire it); a hidden probe of the footer
  scenery's configured height. The repository already uses this pattern
  (`masonry-grid.tsx`, `site-nav.tsx`).
- **Why it cannot oscillate.** Every input is something the decision does
  not move: the holder's height, not `main`'s; the stage; two probes. The
  footer's own box is never read. Checked on the running site: on nine
  page-and-size combinations the inputs were identical with the scenic
  footer and after the footer was made plain. The 3rem hysteresis covers
  the one indirect path (a classic scrollbar appearing or leaving), which
  was not exercised.
- **The footer without its scenery.** Four looks were mocked in the
  browser in all five themes. **Plain** is recommended: links, theme dot
  and copyright on the page colour, about 136 px tall on desktop, with no
  hairline (it cuts through the tail of the fade), no swap to the quiet
  register (still two shorelines) and no kept height (the empty band the
  owner rules out). The plain footer must drop the scenery text shadow,
  which smudges in blue hour (the steward opened the morning-mist mock).
- **Cut or fade.** The footer's box changes at once (animating its height
  would animate the page's length under the reader). The painting cuts
  when removed and fades in when restored, on the existing motion tokens;
  first decisions on a page are never animated; under reduced motion both
  are cuts.
- **First paint.** Where pages draw in the browser, a layout effect
  decides before the first paint. Where they are rendered on the server,
  the server cannot know: it should emit a third value, `pending`,
  presented exactly like plain, so a wrong guess can only reveal a
  painting, never snatch one away (question 2).
- **Two prerequisites, part of the same work.** Name the scenery's numbers
  once as custom properties (the hero's height appears in four places, the
  11rem tail in five), and move `ExhibitionPage`'s reserve under the fade
  into the shared layer: an emulated Home with only its hero shows the
  footer cutting a straight edge across the hero's fade.

### 7.6 Risks, and how it interacts with other findings

1. The threshold is taste (question 1).
2. The same-frame claim and the before-first-paint claim follow from the
   rendering model; neither was proved. They need a film, not an argument.
3. Classic scrollbars, Firefox, Safari and a filmed navigation between a
   long and a short scenery page were not seen.
4. Existing browser tests may assume a scenic footer on short scenery
   pages; `data-scenery` should keep meaning the configured register (it
   is asserted today) and a second attribute carry the state.
5. _With `AU-43`:_ the made-to-order empty state is a short scenery page
   and will take the plain footer; design them together. _With `AU-13`:_
   the theme dot must read on the plain footer in blue hour; whether the
   open pill has room in a 136 px footer was assumed, not seen. _With
   `AU-58`:_ the shared geometry and a page frame touch the same files.
   _With `AU-56`:_ if pages are rendered on the server, `pending` and the
   id fix belong to the same pass.

Report: `footer-scenery`, whole.

## 8. Proposed implementation sequence

Grouped so that recommendations touching the same files and tests are done
once. **A proposal only**; the owner chooses what goes in.

**Step 0 — Verification of what is already built (`AU-16`).** `make ci`,
then `make e2e`, on the branch as it stands, and the corrections they call
for. Recommended before anything else, because every batch below would be
built on eight unchecked commits. Needs the owner's word.

**Batch A — Scenery, header and footer (the batch the owner has asked
for).** `AU-41` with its two prerequisites; `AU-12`, `AU-13`, `AU-22`,
`AU-32`, `AU-45`; and from the clean-ups the page frame of `AU-58` and the
dead scenery variant of `AU-57`, since they touch the same files. Optional
riders: `AU-49`, `AU-54`. One set of files (`site-layout`, `site-header`,
`site-nav`, `site-footer`, `scenery-stage`, `app.css`) and one set of
specs (`site-navigation`, `public-theme-picker`, the scenery checks).

**Batch B — Failure and the shell.** `AU-02`, `AU-03`, `AU-34`, `AU-56`,
`AU-31`, `AU-14`. All in `app.tsx`, the layouts, the page transition and
the gallery's loader; the presentation of `AU-02` needs the owner's eye
first.

**Batch C — Buying.** `AU-01` with `AU-28`, then `AU-29`, `AU-30`,
`AU-48`, `AU-15` (with the real payment adapter), `AU-53`. Mostly
`cart.tsx` and `order.tsx`; together with the owner's outstanding review
of cart wording.

**Batch D — Studio feedback and focus.** `AU-04`, `AU-05`, `AU-11`
(orders and requests); `AU-06`, `AU-07`, `AU-09`, `AU-25` (shared dialogs
and messages); `AU-08`, `AU-24`, `AU-26`, `AU-27`, `AU-40`, `AU-51`,
`AU-50`, `AU-18`. Best done before Cornelia's usability exercise, so she
does not spend it on these.

**Batch E — Home, gallery, artwork, made to order.** `AU-42` (step 1
first), `AU-23`, `AU-47`; `AU-19`, `AU-20`, `AU-46`; `AU-21`, `AU-33`,
`AU-35`, `AU-38`, `AU-44`; `AU-43` with `AU-36`. `AU-43` and `AU-41`
should be seen together.

**Batch F — Words and documents.** `AU-39`, `AU-10`, `AU-55`, `AU-60`,
`AU-61`, `AU-37`, `AU-52`. Many strings are asserted in tests; one pass is
cheaper than several.

**Clean-ups when the files are next touched:** the rest of `AU-57`,
`AU-58`, `AU-59`.

**Alongside, not development:** `AU-17`, the catalog's content.

**Not now:** `AU-62` to `AU-69`.

If one batch must be smaller: the items with P of 80 or more are `AU-01`
to `AU-07`, `AU-10`, `AU-12`, `AU-13`, `AU-14`, `AU-16`, `AU-17`, `AU-19`,
`AU-24` and `AU-41`.

## 9. What could not be evaluated

- **Real devices and other browsers.** Chromium in a container only; touch
  by emulation. Safari, Firefox and a real phone are already required
  before launch.
- **Screen-reader speech.** Roles, names and focus were read; nothing was
  heard.
- **The development Studio.** It needs the owner's second factor. The
  Studio was seen on the browser-testing instance, whose scripts predate
  `a094f40`: the "Featured on homepage" checkbox, its hint and the list's
  mark were judged from source only.
- **The current header and footer with a cart in it**, for the same
  reason: whether a phone buyer sees her cart outside the menu rests on
  emulation.
- **The real payment page.** Only the fake gateway was used.
- **States read but never rendered:** refunded and partly refunded orders;
  a declined order line; a quote that ran out or cannot be paid; a paid
  quote from the Studio's side; three cart notices; the Studio's recovery,
  conflict and signed-out dialogs; working invitation and reset links;
  passkeys (the headless browser has none); 500 and 503.
- **Real content variety.** No piece has a description, size or medium;
  one series exists, and it is by request. Long text, two or more series
  and a directly bought series were emulated.
- **Production behaviour:** compiled assets of today's code (no build was
  run; the stale build was read for the order of events only), the host,
  caching, whether pages will be rendered on the server.
- **Scrolling cost under the glass panel's blur**, and page weight on a
  slow phone: for real hardware.
- **Classic scrollbars; a filmed page transition between long and short
  scenery pages; the timing claims of section 7.**
- **Saving Site settings and changing collections or subjects** (out of
  bounds on a shared instance); dragging photographs to reorder; the
  administrator's view of the catalog side.
- **Whether the eight unverified commits pass the project's checks.**
- Not every page was seen in every theme at every size; the three themes
  other than morning-mist and blue-hour were mostly spot-checked.

Left on the browser-testing instance by the auditors, all throw-away and
removed by the next test run: pieces, series, orders, requests, messages
and people whose names begin "Audit". Its shop was switched on for a while
and put back as found (confirmed by a second read). The development
database and catalog were not written to.

## 10. Verification and acceptance for the eventual work

**Automated, when the owner approves it**

- First: `make ci` and a whole `make e2e` on the branch as it stands
  (`AU-16`), before any batch.
- After each batch: `make ci`; the browser specs of the pages touched; the
  automated accessibility check on changed pages in all five themes; then
  a whole `make e2e` before the batch is called done.
- New tests the recommendations call for:
    - `AU-41`: a unit test of the pure decision function (every row of the
      measured table is a ready case, with hysteresis both ways); browser
      tests at the measured sizes for made to order, the gallery with 0, 1,
      3 and 4 results, Home, Contact, the empty cart and a page with
      `footerScenery: 'none'`, each asserting the footer's links and theme
      dot are present and operable; a filter–clear–filter sequence with at
      most one state change per step; a resize sweep across the threshold
      and back; a scroll with a counter in the measuring function, expecting
      zero calls.
    - `AU-01`, `AU-28`: the cart's unsaved-edit and refused-quantity cases.
    - `AU-02`, `AU-03`: one test per forced failure (render error, 500, 419
      on a public form, offline, a missing page script, Studio 403 and 404);
      the gallery's failed batch (one request, no dialog, a working second
      press); the save queue's `refused` case in its own unit tests.
    - `AU-07`: no focused control covered by the bar; focus back on the
      opener after every dialog.
    - `AU-12`: the header at 768, 834 and 1024 with and without a cart.
    - `AU-33`: `sizes` at one window wider than the panel.
- Test definitions that assert strings or positions and must change with
  the work, never be weakened to fit it: `site-navigation`,
  `public-theme-picker`, `site-home`, `public-home`, `shop-made-to-order`,
  the shop order and quote specs, the people and collections specs, and
  any that tab through sign-in.

**By hand, before acceptance**

- A real phone and a real tablet, portrait and landscape: the featured
  panel with a mixed set (`AU-42`); the header at tablet width; the footer
  on made to order while the address bar slides; the tile sweep; the
  thumbnail editor.
- Real Safari and real Firefox, on the same pages.
- The five themes by eye for everything in batches A and E, blue hour
  especially (`AU-13`, the plain footer, focus rings).
- Reduced motion, forced colours, and a platform with classic scrollbars.
- A keyboard walk of the Studio's artwork editor, one dialog of each kind,
  and the sign-in page.
- A screen reader on Home, the gallery, an artwork page, the cart and one
  Studio editor. Nothing in this audit stands in for that.
- A film of a navigation long → short → long between Home and made to
  order, and of a first load of made to order, for flicker (`AU-41`).
- One deliberate check with the real payment adapter of "cancel pressed
  after paying, before the confirmation arrives" (`AU-15`).
- Every email in one real mail client (`AU-52`).
- The owner's eye on: the footer threshold; the plain footer; the blue
  hour dot; the failure page; the picker above the picture.

**Acceptance.** A recommendation is done when its own "check" passes, the
automated checks are green, and the owner has seen it. "Implemented" and
"verified" are to be reported separately, as before.

## 11. Questions for the owner

The audit cannot settle these. Each names the recommendations that wait on
it.

1. **The footer's threshold** (`AU-41`). "Less than about 30% of the
   window, unless the gap is already taller than the footer painting."
   Would you look at a harness page showing one short page at several
   sizes with the threshold adjustable, before the number is fixed? And is
   it right to keep both paintings when a short page fits a tall window,
   and to apply the same rule on phones?
2. **Footer scenery before scripts run** (`AU-41`). Where a page is
   rendered on the server, scenery pages would show the plain footer and
   reveal the painting once measured. Acceptable? Is `footerScenery:
   'none'` the page-level disablement you have in mind?
3. **Made to order, "enabled" and "disabled"** (`AU-43`). There is no
   switch today. A Site setting like the one for commissions? Should the
   menu link disappear while there is nothing to show?
4. **The words for the request note** (`AU-36`). "By request", or
   something that says what differs, such as "Quoted first"?
5. **The picker on phones** (`AU-42`). May it move above the picture below
   the desktop layout, amending `D-229`? If so, step 1 only, or step 2
   tried on a real phone?
6. **Verification** (`AU-16`). May `make ci` and `make e2e` now be run on
   the branch as it stands?
7. **Ask first, or act and offer undo?** (`AU-09`). Which should pieces,
   series and pages all follow for "Take off the site" and "Move to
   trash"? Should Escape close the thumbnail editor after a change?
8. **The failure page** (`AU-02`). One quiet themed page modelled on
   not-found for all cases, and for an expired form "send again, your
   words are kept"? Is maintenance mode (503) part of how the site will be
   deployed?
9. **Trying a look in production** (`AU-50`). How is Cornelia meant to see
   a look on the real site before choosing it for every visitor?
10. **Photograph labels** (`AU-17`). Should working labels be shown to
    visitors at all, or only labels she marks as captions? Who chooses the
    piece that stands for each collection?
11. **Phones: one column or two** (`AU-44`)? `D-045` says two; 360-wide
    phones get one. May made to order differ?
12. **Tablets** (`AU-12`). Is the phone-style menu acceptable on an
    upright tablet? Should "Cart (2)" show in the phone header (`AU-49`)?
13. **Email** (`AU-40`, `AU-52`). How does Cornelia read and send email (a
    program or a web page), and is a site contact address guaranteed in
    production?
14. **Payment** (`AU-15`, `AU-53`). Tax: if `gateway` is chosen the cart
    needs a note. Should a quote have a ceiling above which the Studio
    asks twice, or is reading the total back enough (`AU-05`)?
15. **Who answers?** (`AU-55`, `AU-39`). Do contact messages and troubled
    orders go to Cornelia or to the person who looks after the site? On a
    request, is someone who has asked but not paid "the buyer"? Is
    Cornelia an owner or an administrator in the Studio (`AU-10`,
    `AU-24`)?
16. **Small wordings.** Typeface names in the look descriptions;
    "Featured on homepage" or "home page"; "Orders" as the name of the
    first orders tab.
17. **Two approved details** (`AU-13`, `AU-37`, `AU-54`). A stronger
    hairline on the closed theme dot in the dark theme only; the tile
    dot's focus ring in the dot's own colours; the standard focus ring
    beside the navigation's rail.
18. **Rendering on the server in production.** It decides whether `AU-56`
    is a launch item, and it would bring back a one-time reflow of the
    gallery's grid at load that browser-drawn pages do not have.
19. **Is a stated level of accessibility conformance wanted** (for
    example WCAG 2.2 AA)? If so the next step is a pass with a real
    screen reader and a real phone.
20. **Dead code** (`AU-57`). May the unused starter files and the unused
    `gallery` scenery variant be removed?
