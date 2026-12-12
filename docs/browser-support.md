# Browser support

What the site needs from a browser, what happens where a browser lacks it,
and what has and has not been checked. Written on 11 December 2026 as part
of the final design refinement (package C2 of
[plans/final-refinement.md](plans/final-refinement.md)); keep it current
when a newer browser feature comes into use.

The version numbers were checked on 11 December 2026 against MDN's
browser compatibility data (the `mdn/browser-compat-data` repository at
commit `5ffb51d`), the Vite and Tailwind CSS documentation, and the
installed packages; the sources are listed under "References" at the end.
In that data Edge has Chrome's numbers from Edge 79 on, and Safari on iOS
has Safari's, so only Chrome and Safari are given unless they differ.

Three kinds of statement are kept apart below:

- **The technical floor**: what the build targets and the code requires,
  read from the build's configuration and the installed packages.
- **Inferred compatibility**: what a browser at a given version should do,
  reasoned from the version tables. Not run.
- **Tested**: what was run, in which engine and version. Only the engines
  Playwright bundles, headless, in a container (see "What was run" below).

## Policy

**Approved by the owner on 11 December 2026.**

- **Primary support.** Maintained releases of Chrome, Edge, Firefox and
  Safari, with their mobile versions (Chrome and Firefox on Android,
  Safari on iPhone and iPad), released within a rolling two-year window
  and at or above the technical floor below. On 11 December 2026 the
  window starts at Chrome and Edge 132, Firefox 134 and Safari 18.2
  (released between December 2024 and January 2025), all well above the
  floor.
- **Extended compatibility.** Older browsers at or above the floor should
  stay usable where that is practical. Not every historical version is
  regression-tested.
- **Legacy browsers.** Below the floor, best effort only: no engineering
  aimed at old browsers and no blanket polyfill bundles.
- **Functional and decorative.** Navigation, browsing the artwork, forms,
  buying and the rest of what the site offers should work reliably.
  Decoration may fall back to something plainer where a browser lacks the
  feature behind it.
- **The Studio.** Use a current, security-maintained browser.
- **Polyfills.** The progressive-enhancement approach and the fallbacks
  below stay. A polyfill is added only when a real compatibility gap
  justifies it.
- **Accessibility.** WCAG 2.2 level AA remains the pragmatic target. No
  conformance is claimed until it has been verified (see "Accessibility"
  below).

Within the primary window, three of the features newer than the floor are
still missing somewhere: view transitions in Firefox before 144,
`text-wrap: pretty` in Firefox and in Safari before 26, and
`requestIdleCallback` in every released Safari. Each is decoration, and
each has its fallback (see the table below).

## The technical floor

There is no `browserslist`, and `vite.config.ts` sets no `build.target`,
so the build takes Vite's default. The floor comes from two places:

| Where                                                                                     | Chrome and Edge | Safari (macOS and iOS) | Firefox | Source                                                                                                                                                   |
| ----------------------------------------------------------------------------------------- | --------------- | ---------------------- | ------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Vite's default target, `baseline-widely-available` (installed: `vite-plus-core` 8.3.8001) | 111             | 16.4                   | 114     | `ESBUILD_BASELINE_WIDELY_AVAILABLE_TARGET` in the installed Vite (`dist/vite/node/chunks/node.js`); the same list in Vite's `build.target` documentation |
| Tailwind CSS 4, which the stylesheet is written in (installed: 4.3.5)                     | 111             | 16.4                   | 128     | Tailwind's compatibility page: "the core functionality of the framework specifically depends on these browser versions"                                  |

So the effective floor is **Chrome and Edge 111, Safari 16.4 (macOS and
iOS), Firefox 128**: browsers of March 2023 (Chrome 111 on 7 March,
Safari 16.4 on 27 March) and July 2024 (Firefox 128 on 9 July). Vite's
`build.cssTarget` defaults to the same target. Vite turns newer
JavaScript syntax into what those browsers read and flattens nested CSS;
its documentation says it "only handles syntax transforms and does not
cover polyfills", so nothing missing is added. The browser requirements
of React (19.3.1), Inertia (`@inertiajs/react` 3.11.0) and Motion
(15.0.1) were not looked up for this document; their code is bundled
through the same target.

Below the floor nothing is promised and nothing has been tried. What is
believed (inferred, not run): Safari before 15.4 reads none of the
stylesheet's layers (cascade layers came in Safari 15.4) and shows the
site unstyled; Safari 15.4 to 16.3 reads the layers but not the
breakpoints (`width >= 40rem`, a range media query, came in Safari 16.4),
so every window gets the phone layout, and the script may not run. In
practice that means an iPhone 7 or older (iOS 16 needs an iPhone 8 or
later, so they stop at iOS 15), and Safari on a Mac that stops at macOS
10.15 (Apple's release notes offer Safari 16 as an update on macOS 11 and
12, not on Catalina, which stops at Safari 15).

## What each feature needs, and what happens without it

The "First versions" column is from MDN's compatibility data. "Inside the
floor" means every browser at or above the floor has the feature, so no
fallback is needed. The fallbacks that matter are for the features that
came later than the floor: there are five (view transitions, subgrid,
balanced and pretty text, the fetch priority hint, idle callbacks), and
each loses only polish. What a browser without a feature does is inferred
unless the last column says it was checked.

### Newer than the floor

| Feature                                              | Where the site uses it                                                                                  | First versions                                                                                                                                                                   | Without it                                                                                                                                                                        | How that is known                                                                                                   |
| ---------------------------------------------------- | ------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| View Transition API (`document.startViewTransition`) | The cross-fade when a visitor changes the look (`lib/site-theme.ts`, two rules at the end of `app.css`) | Chrome 111, Safari 18.0, Firefox 144                                                                                                                                             | The look changes at once, in place: same page, same scroll, focus back on the dot. Detected (`typeof doc.startViewTransition === 'function'`), also skipped under reduced motion. | Checked in Chromium with the function deleted before the page loads (11 December)                                   |
| CSS subgrid                                          | The line of related pieces on a piece's page, from the tablet width up (`pages/site/artwork.tsx`)       | Chrome 117, Safari 16.0, Firefox 71                                                                                                                                              | Chrome and Edge 111 to 116 only. Each card lays itself out: pictures and titles are whole and in order, but the pictures no longer stand on one line.                             | Checked in Chromium with the declaration overridden to what such a browser computes; picture in the evidence folder |
| `text-wrap: balance` and `pretty`                    | Headings and lead paragraphs on most public pages and some Studio headers                               | balance: Chrome 114, Safari 17.5, Firefox 121. pretty: Chrome 117, Safari 26, not in Firefox. (Tailwind writes the `text-wrap` shorthand, so these are the shorthand's numbers.) | Lines break the ordinary way.                                                                                                                                                     | Reasoned; an unknown value is ignored                                                                               |
| `fetchpriority`                                      | The hero painting, where a page asks for it first (`scenery-stage.tsx`)                                 | Chrome 101, Safari 17.2, Firefox 132                                                                                                                                             | The browser chooses the order itself.                                                                                                                                             | Reasoned; an unknown attribute is ignored                                                                           |
| `requestIdleCallback`                                | Fetching the featured panel's next picture ahead of time (`featured-pieces.tsx`)                        | Chrome 47, Firefox 55. Not in any released Safari: only behind a setting in Safari Technology Preview                                                                            | The picture is fetched two seconds later instead. Detected.                                                                                                                       | Read in the code                                                                                                    |

### At or inside the floor

| Feature                                                                                                       | Where the site uses it                                                                                                                                                                                                                              | First versions                                                                                                                                                                            | Notes                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| ------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| CSS masks (`mask-image`)                                                                                      | The hero and footer paintings' soft lower edge; the signature in the header (drawn as a mask filled with the theme's ink); the feathered edge of a photograph coming in over another in a gallery tile (`.photo-reveal`, moved by `--photo-reveal`) | Unprefixed: Chrome 120, Safari 15.4, Firefox 53. With `-webkit-`: Chrome 1, Safari 4, so every browser at the floor                                                                       | Every mask in `app.css` is written twice, `-webkit-mask-image` first, and the built stylesheet keeps both, so Chrome 111 to 119 are covered. The signature depends on it: a new mask must be written both ways. Nothing sets a mask from script.                                                                                                                                                                                                             |
| `clip-path` with a basic shape                                                                                | The authored thumbnail masks (`lib/thumbnail/mask.ts`, an `ellipse()` set as an inline style) and the theme picker's pill opening out from its dot (`inset()`)                                                                                      | Unprefixed: Chrome 55, Safari 9.1, Firefox 54 (basic shapes)                                                                                                                              | A new mask shape that uses `shape()` or `path()` would be newer than the floor (the file's comment mentions `shape()` as possible): check before adding one.                                                                                                                                                                                                                                                                                                 |
| Container queries and container units (`cqw`, `cqh`, `cqi`)                                                   | The masonry grid's columns and the tile titles; "Turn it over"; the home page's line of phrases (`PhraseLine`); the featured panel's picture sizes (inline styles); the scenery stage on very wide screens                                          | Chrome 105, Safari 16.0, Firefox 110                                                                                                                                                      | Inside the floor. Without them the grid would be one column and the phrases would wrap as plain text.                                                                                                                                                                                                                                                                                                                                                        |
| `:has()`                                                                                                      | The Studio's toast lift and scroll padding above a save bar; the artwork page's spacing under an empty answer; the plain footer under a short exhibition (`sparse-exhibition`); focus rings on the Studio's grouped choices                         | Chrome 105, Safari 15.4, Firefox 121                                                                                                                                                      | Inside the floor, because Tailwind already needs Firefox 128. Each use was written so that a browser without it keeps the safe state (the painting stays, the toast stays lifted).                                                                                                                                                                                                                                                                           |
| Viewport units `svh` and `dvh`                                                                                | Page frames (`min-h-svh`), the largest height of a piece's picture (`70svh`, `72svh`), the thumbnail editor's dialog (`100dvh`)                                                                                                                     | Chrome 108, Safari 15.4, Firefox 101                                                                                                                                                      | Inside the floor. The choice is deliberate: `svh` for pages, so nothing jumps when a phone's address bar hides; `dvh` for the one dialog that must fit what is visible now. Plain `vh` is used once (a picture inside a page's text). How a real iPhone behaves is not checked.                                                                                                                                                                              |
| Pointer events, pointer capture, `touch-action`                                                               | Dragging between a tile's photographs (`tile-photos.tsx`: `touch-action: pan-y pinch-zoom`, so the page still scrolls and zooms); the thumbnail editor's frame and handles (`touch-action: none`); the theme picker closing on a press outside      | Chrome 55, Safari 13, Firefox 59                                                                                                                                                          | Inside the floor. Every drag has a keyboard way and a pressed way (the dots and arrow keys; the "Exact position and size" fields; "Move up" and "Move down" for the Studio's photographs, which are dragged with the browser's own drag and drop). Touch itself, on glass, is not checked: Playwright's phone is a desktop engine with a small window.                                                                                                       |
| `backdrop-filter`                                                                                             | The glass panel, the header over scenery, the theme picker's pill, the hero's button                                                                                                                                                                | Chrome 76, Firefox 103; Safari 9 with `-webkit-`, 18.0 without                                                                                                                            | The built stylesheet carries both spellings. Without the blur each of these still has its own background colour (`bg-glass`, `bg-header`, `bg-card/85`): the glass panel was looked at in Chromium with the filter switched off, the others are read from their classes.                                                                                                                                                                                     |
| Responsive pictures: `srcset` and `sizes` on `<img>`, WebP                                                    | Every artwork picture and thumbnail; scenery                                                                                                                                                                                                        | WebP: Chrome 32, Firefox 65, Safari 14 (on a Mac, only with macOS 11 or later). `srcset` and `sizes`: older still                                                                         | All derivatives are WebP with no JPEG beside them, and no `<picture>`. None is needed at the floor. The picture named for link previews (`og:image`) is WebP too: some preview services may not show it (believed, not checked; see "Not a browser matter" below).                                                                                                                                                                                           |
| `loading="lazy"`, `decoding="async"`                                                                          | Pictures below the first screen; scenery                                                                                                                                                                                                            | `loading`: Chrome 77, Safari 15.4, Firefox 75. `decoding`: Chrome 65, Safari 11.1, Firefox 63                                                                                             | Inside the floor.                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `prefers-reduced-motion`                                                                                      | One rule at the end of `app.css` stops every animation and transition; the scripted movements ask it themselves (page transitions, tile photographs, the featured panel, the look's cross-fade)                                                     | Chrome 74, Safari 10.1, Firefox 63                                                                                                                                                        | Inside the floor. Tested in Chromium on the public pages, the footer and the Studio's answers.                                                                                                                                                                                                                                                                                                                                                               |
| `forced-colors`                                                                                               | Rules for the signature, the photograph dots, the theme dots, buttons and focus rings                                                                                                                                                               | Chrome 89, Firefox 89. Safari reads the query from 16 but it never matches `active`: Apple's systems have no forced-colours mode                                                          | Looked at in Chromium's emulation on four public pages, laptop and phone (11 December): words, links, fields, the signature and the dots all show. A gallery tile loses its card edge, as every background does. Windows' real High Contrast with a real browser is not checked.                                                                                                                                                                             |
| `color-mix()`, `oklch()`                                                                                      | Throughout the tokens and Tailwind's opacity utilities                                                                                                                                                                                              | `color-mix`: Chrome 111, Safari 16.2, Firefox 113. `oklch`: Chrome 111, Safari 15.4, Firefox 113                                                                                          | Inside the floor (Chrome's is exactly the floor). Tailwind also writes a plain fallback before each `color-mix`.                                                                                                                                                                                                                                                                                                                                             |
| `@property`, cascade layers, range media queries                                                              | Tailwind's own machinery                                                                                                                                                                                                                            | `@property`: Chrome 85, Safari 16.4, Firefox 128. Layers: Chrome 99, Safari 15.4, Firefox 97. Ranges: Chrome 104, Safari 16.4, Firefox 102 (63 for the name-first form, `width >= 40rem`) | These are what put the floor where it is.                                                                                                                                                                                                                                                                                                                                                                                                                    |
| CSS nesting                                                                                                   | In the source only                                                                                                                                                                                                                                  | Chrome 120, Safari 17.2, Firefox 117 (Chrome 112 and Safari 16.5 in part)                                                                                                                 | Flattened by the build: the built stylesheet has no nested rule (checked in `public/build`).                                                                                                                                                                                                                                                                                                                                                                 |
| `overflow-wrap: anywhere`, `overflow: clip`, `aspect-ratio`, `:focus-visible`, individual `translate`/`scale` | Public headings; the hero; picture boxes; every focus ring; the motion utilities                                                                                                                                                                    | All by Chrome 104, Safari 16.0, Firefox 89                                                                                                                                                | Inside the floor.                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `inert`                                                                                                       | The page that is being left during a page transition (`motion/page-transition.tsx`)                                                                                                                                                                 | Chrome 102, Safari 15.5, Firefox 112                                                                                                                                                      | Inside the floor.                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `structuredClone`, `IntersectionObserver`, `ResizeObserver`                                                   | The save queue; the gallery's "load more as the end comes near"; the masonry grid and the navigation's fit                                                                                                                                          | All by Chrome 98, Safari 15.4, Firefox 94                                                                                                                                                 | Inside the floor.                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `BroadcastChannel`                                                                                            | Telling the Studio's other tabs that she has signed in again                                                                                                                                                                                        | Chrome 54, Safari 15.4, Firefox 38                                                                                                                                                        | Wrapped in `try`: without it, coming back to the tab or pressing "Try now" still works.                                                                                                                                                                                                                                                                                                                                                                      |
| `crypto.randomUUID`, `navigator.clipboard`                                                                    | The Studio: a photograph's upload, starting a series, copying an address                                                                                                                                                                            | `randomUUID`: Chrome 92, Safari 15.4, Firefox 95. `clipboard`: Chrome 66, Safari 13.1, Firefox 63                                                                                         | MDN marks both as available **only in secure contexts**: HTTPS, or a loopback address such as `localhost`. The save queue has a fallback; uploads and "start a series" do not, and the Series list calls `randomUUID` as it is drawn, so over plain HTTP by address that whole screen fails, not only its button. Staging and production must serve the Studio over HTTPS, as planned; over plain HTTP by address, uploading and the Series list would fail. |
| Passkeys (WebAuthn, through `@laravel/passkeys` and `@simplewebauthn/browser`)                                | Signing in to the Studio                                                                                                                                                                                                                            | WebAuthn: Chrome 67, Safari 13, Firefox 60 (USB security keys only at first). Passkey autofill (`isConditionalMediationAvailable`): Chrome 108, Safari 16, Firefox 119                    | Optional: the password remains. Whether a passkey can be made also depends on the system and its password manager, not only the browser. Tested only with Chromium's virtual authenticator.                                                                                                                                                                                                                                                                  |

Not used at all: the `<dialog>` element and the popover API (dialogs and
menus are Radix's, built from ordinary elements), `scrollbar-gutter`,
anchor positioning, `@starting-style`, scroll-driven animations, relative
colour syntax, `light-dark()`.

## Polyfills and dependencies

None added, and none recommended, as the policy asks. Every feature newer
than the floor is decoration with a plain result without it, and the two
with script (view transitions, idle callbacks) are detected before use. A
polyfill would only serve browsers below the floor, where the stylesheet
itself does not work.

## Focus

Focus is managed in script in a few places, none of which needs anything
newer than the floor:

- A dialog opened by a button's state gives the focus back to that button
  when it closes, or to the nearest part of the page still there
  (`hooks/use-return-focus.ts`). It remembers `document.activeElement` as
  the dialog opens. Safari on a Mac, and Firefox on a Mac, do not give a
  button the focus when it is pressed with the mouse, so there the focus
  has nowhere to return to after a mouse press; a keyboard user's button
  always has the focus, and that is whom the rule (WCAG 2.4.3) is for.
  Believed from how those browsers behave; not checked in real Safari.
- After a Studio action, the focus goes to its answer once no dialog is
  left (`hooks/use-action-answer.ts`).
- After a public page transition, focus that was inside the page being
  left goes to `<main>`; focus in the header or footer stays where it is
  (`motion/page-transition.tsx`).
- The save bar never covers the focused control (scroll padding with
  `:has()`; WCAG 2.2, 2.4.11).

`studio-focus.spec.ts` and `problems.spec.ts` test these. They are now
part of the Firefox and WebKit selection (see "What was run" below).

## Accessibility: the evidence, and what is missing

The target is a pragmatic WCAG 2.2 level AA. **No conformance is claimed.**
What exists:

- **The automated check** (axe-core, `a11y-support.ts`): every kind of
  public page in all five themes on a laptop window and in the first theme
  on a phone; the shop's pages; the Studio's main screens on laptop and
  phone, with a dialog open, a form refused, a menu open. A program finds
  roughly a third of what WCAG asks.
- **Keyboard and focus tests**: the phone menu, the theme picker, the tile
  photographs' dots and arrow keys, the picture viewer, the Studio's
  dialogs and answers, the sign-in page's order, the save bar.
- **Contrast**: axe measures text on plain backgrounds in every theme. By
  hand in this pass: the current navigation link on the solid header,
  4.75:1 at its worst.
- **Reduced motion and forced colours**: as in the table above.
- **Target size** (WCAG 2.2, 2.5.8): the photograph dots, the smallest
  controls known, are 24 by 24 CSS pixels. No survey of every control has
  been made.

What is missing before anything could be claimed:

- A person using a screen reader (VoiceOver on a Mac and an iPhone, NVDA
  on Windows) through the main journeys: browsing, a piece's views,
  buying, a request, and the Studio's editors.
- Real devices: touch, zoom to 200% and 400%, the on-screen keyboard over
  the forms, text spacing overrides.
- Contrast of words **over scenery** (the header's links, the hero's
  phrases and button, the footer's links): axe cannot measure text over a
  picture, and it has not been measured by hand at every width and theme.
- Windows High Contrast in a real browser.
- The WCAG 2.2 criteria no program checks: dragging alternatives (2.5.7),
  consistent help (3.2.6), redundant entry (3.3.7), accessible
  authentication (3.3.8). Each has been considered in the design; none has
  been reviewed by a person against the criterion.

## What was run for this assessment

All on 11 December 2026, on the browser-testing instance with synthetic
pieces. The engines are the ones Playwright 1.65.2 bundles, in its
container image (`mcr.microsoft.com/playwright:v1.65.2-noble`, Ubuntu
24.04), run headless:

| Engine   | Version tested                                    | What it is                                                                                                               |
| -------- | ------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| Chromium | 159.0.8154.6 (Chrome for Testing, headless shell) | Chrome's engine on Linux. The phone is the "Pixel 7" profile: a small window and a phone's user agent                    |
| Firefox  | 159.0                                             | Playwright's build of Firefox on Linux. No phone (Playwright has none for Firefox)                                       |
| WebKit   | 27.2                                              | Playwright's build of WebKit on Linux, reporting `Version/27.2`. The phone is the "iPhone 15" profile, on the same build |

The versions were read from Playwright's `browsers.json`, matched to the
browsers installed in the image, and confirmed by launching each engine
(11 December). Playwright's Firefox is three releases behind Firefox's own
(162, released 8 December 2026, per MDN's data). **None of them is a
browser at the floor**, Playwright's
WebKit is not Safari, and nothing ran on a Mac, an iPhone, an iPad or an
Android device (see [browser-testing.md](browser-testing.md)). What the
floor's browsers do is inferred from the tables above, except where a
feature could be switched off.

| What                                                                                                                                                               | Engine   | Result                                                                                                 |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------- | ------------------------------------------------------------------------------------------------------ |
| The look changed with `startViewTransition` deleted                                                                                                                | Chromium | Passed: same page, look and headline changed, focus back on the dot, no error                          |
| Related pieces with subgrid switched off                                                                                                                           | Chromium | Whole and in order; the pictures stand at different heights. Decoration lost, nothing else             |
| Forced colours on Home, Gallery, a piece and Contact, laptop and phone                                                                                             | Chromium | Looked at: everything shows                                                                            |
| The glass panel with `backdrop-filter` switched off                                                                                                                | Chromium | Looked at: readable on its own background                                                              |
| `public-exhibition-footer`, `public-artwork`, `public-problems`, `public-theme-picker` (laptop and iPhone sizes); `studio-focus`, `problems`, `site-home` (laptop) | WebKit   | 158 passed, 8 skipped (tests written for one size), 1 failed for a reason that is not WebKit's (below) |
| The same, laptop size only (Playwright has no Firefox phone)                                                                                                       | Firefox  | 114 passed, 9 skipped, none failed                                                                     |
| The accessibility check with WCAG 2.2's rule added: public pages, Studio screens, shop pages                                                                       | Chromium | 86 passed and 13 passed; nothing found. The rule is now part of the check                              |
| `public-theme-picker` ten times over, after its repair                                                                                                             | Chromium | 108 passed                                                                                             |

The one WebKit failure was `site-home.spec.ts`, "in forced colours…": a
locator that had just become ambiguous in every engine, because the
signature's button had been renamed an hour before. It was repaired in the
test by the time Firefox ran, where it passed; it has not been run
again in WebKit.

The whole of `make e2e-browsers` was then run on the finished tree
(`63c501d`, the final refinement's C3 package, recorded in
`docs/plans/final-refinement.md`). **Firefox: 291 passed, none failed.
WebKit: 448 passed, 1 failed**, the upload held in WebKit below; the
forced-colours test above passed there. The run before it found one
defect of the site in every engine (a tile believing it had been dragged,
`3e0ad38`) and several tests written to Chromium's behaviour, made
engine-neutral; the record lists them, and
[browser-testing.md](browser-testing.md) keeps what they teach.

`studio-focus`, `problems` and `site-home` were not in the Firefox and
WebKit selection before; they are now
(`playwright.browsers.config.ts`), since focus, failed pages and
container units are where engines differ.

Evidence (pictures and measurements, not in Git):
`storage/app/design-audit/2026-12/refinement/C2/`.

## Three reliability notes

### An upload held in WebKit

Recorded in [browser-testing.md](browser-testing.md): in Playwright's
WebKit, a photograph whose upload the test holds back while a leave is
refused sometimes never arrives. Never seen in Chromium or Firefox.

Run again on 11 December with the one test that still shows it
(`artwork.spec.ts`, "the wizard: a double click starts one piece…"), in
WebKit: ten times with four running at once, **5 failed**, among them
all four that started together; six times one at a time, **none failed**.
So a single page that holds one upload and refuses a leave delivers the
photograph every time, and it is lost only when several WebKit pages
hold uploads at the same moment. A person in Safari has one such page.
That makes a defect of the site in Safari less likely, and a limit of the
test engine's held requests more likely. It is not an explanation. The
test is unchanged, and the check in real Safari before launch stands:
start a large photo, press "All pieces", choose to stay, and see that the
photo arrives.

### The hydration warning under reduced motion

Repaired in `40f8f77` (AU-56): under reduced motion the first page is now
built in the browser as the server built it. It was checked by script on
the development site, which renders pages on the server: no hydration
message with or without reduced motion.

**Nothing guards it.** The browser-testing instance does not render on
the server, so no test would notice the warning coming back. A guard
would take: building the server bundle in the instance (`vp build --ssr`),
running Inertia's rendering process beside the instance's application,
and one test that opens a public page with reduced motion and expects no
console message (`watchForProblems` already collects them). That is a
change to the test infrastructure and to how long every run takes to
start.

**Recommended, not built (the owner's closeout, 11 December 2026).** If
production renders on the server, guard it with a small gate of its own,
run on its own and not part of `make e2e`, so that no ordinary run starts
more slowly:

- a make target (for instance `make e2e-ssr`) that builds the server
  bundle (`npm run build:ssr`), starts Inertia's rendering process in the
  test instance, and runs only specs named `ssr-*.spec.ts`;
- one spec that opens the home page, the gallery, a piece, made to order
  and the contact page, with and without reduced motion and in two
  themes, and expects: the page's HTML to arrive already rendered; no
  hydration message on the console; and every `aria-labelledby`,
  `aria-describedby` and `aria-controls` to name an element that exists
  after hydration (identifiers made by React's `useId` must agree between
  server and browser);
- run before a release and whenever the rendering set-up changes, and in
  CI if the hosting plan keeps server rendering.

How production renders, and therefore whether this gate is wanted and
where it runs, is decided with the hosting verification.

### "The scroll stays where it was" in the theme picker's test

`public-theme-picker.spec.ts` failed once each in three packages' runs,
always on a busy machine and always by about 62 px, and passed when run
again. Traced on 11 December, frame by frame: the scroll moved as the
test pressed a look, before the look changed, and no part of the page
changed size. The cause was the test, not the site. It pressed a look
while the pill was still growing out of its dot; the look was clipped
away at that instant, and Playwright, trying again, scrolled the page
itself to bring the look's lower edge to the window's. A person cannot
do that.

The test now waits for the pill to finish opening (`opened()`), and
checks exactly what it checked before. A first guess, that a late font
moved the page, was tested and was wrong: with the new look's fonts held
back by 1.5 seconds, Contact kept its height to the pixel. (The site
waits up to 350 ms for a look's regular fonts and up to 1.5 s for its
scenery before changing; that was left as it is.)

## Not a browser matter, but found on the way

- **Link previews.** The picture a page names for sharing is a WebP file.
  Most services show WebP now; whether the ones the owner cares about do
  (messages on a phone, Facebook, Pinterest) should be tried on staging
  with a real link.
- **Font fallbacks.** The build prints that "optimized font fallbacks"
  are off because the optional `fontaine` package is absent. With it, the
  system font shown while a theme's font loads would take the same room,
  and a late font would move nothing. It is a new development dependency,
  so it is not added here: a candidate for the owner, of small value.

## References

All accessed on 11 December 2026.

- MDN browser compatibility data, the raw files for each feature above,
  at commit `5ffb51d`:
  <https://github.com/mdn/browser-compat-data> (for example
  <https://raw.githubusercontent.com/mdn/browser-compat-data/main/css/selectors/has.json>;
  release dates from `browsers/chrome.json`, `edge.json`, `firefox.json`,
  `safari.json` and `safari_ios.json`)
- Vite, building for production, browser compatibility:
  <https://vite.dev/guide/build>
- Vite, `build.target` and `build.cssTarget`:
  <https://vite.dev/config/build-options>
- Tailwind CSS, compatibility: <https://tailwindcss.com/docs/compatibility>
- MDN, `Crypto.randomUUID()`:
  <https://developer.mozilla.org/en-US/docs/Web/API/Crypto/randomUUID>
- MDN, `Navigator.clipboard`:
  <https://developer.mozilla.org/en-US/docs/Web/API/Navigator/clipboard>
- MDN, secure contexts:
  <https://developer.mozilla.org/en-US/docs/Web/Security/Defenses/Secure_Contexts>
- MDN, image file types (WebP):
  <https://developer.mozilla.org/en-US/docs/Web/Media/Guides/Formats/Image_types>
- Can I use data for WebP:
  <https://raw.githubusercontent.com/Fyrd/caniuse/main/features-json/webp.json>
- Apple, Safari 16 release notes:
  <https://developer.apple.com/documentation/safari-release-notes/safari-16-release-notes>
- Apple, iOS 16 compatible devices: <https://support.apple.com/HT213411>
- In the repository: `node_modules/vite/dist/vite/node/chunks/node.js`,
  `node_modules/playwright-core/browsers.json`, `package.json`,
  `vite.config.ts`, `compose.yaml` (the `browser` service)
