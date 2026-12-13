# Browser testing

Pages are checked in a real headless browser with
[Playwright](https://playwright.dev). Tests never run against the
development site: every run gets a separate application instance, the
**browser-testing instance**, reset to a known state first (`D-073`).
Everything runs in containers; nothing is installed on the host and
nothing is added to the app image.

## Commands

The dev stack must be up (`make up`): the instance uses its database
server and its installed dependencies.

| Command                                                        | Does                                                                                    |
| -------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| `make e2e`                                                     | Runs every browser test on three viewports                                              |
| `make e2e ARGS="tests/Browser/smoke.spec.ts --project=mobile"` | Passes options through to Playwright: a file, a project, `-g "name"`, `--repeat-each=3` |
| `make e2e-gate`                                                | Runs only the tests tagged `@gate`, the set CI runs                                     |
| `make e2e-browsers`                                            | Runs a focused selection in Firefox and WebKit ([below](#firefox-and-webkit))           |
| `make screenshots`                                             | Writes a full-page screenshot of each styleguide page, theme and viewport               |
| `make guide-screenshots`                                       | Retakes the pictures in the [guide](guide/README.md) into `docs/guide/images/`          |
| `make browser-image`                                           | Fetches the browser image if it is missing; the commands above do this for you          |

All five test commands take the same path (`containers/e2e/run.sh`):

1. **Lock.** A second run started while one is in progress stops at once
   with a message saying so; it never resets the instance under the first.
2. **Database.** Creates `cornelia_e2e_test` and its account if missing.
3. **Fresh instance.** Removes and recreates the instance's containers. On
   start it empties its storage and runs `migrate:fresh` and the seeders
   (`php artisan e2e:reset`).
4. **Build.** `npm run build`; the instance serves the compiled assets.
5. **Test.** Playwright runs in its container with output in a folder of
   its own (below).

A whole run takes about seven minutes. The instance stays up
afterwards, at `http://localhost:8100`, so its state can be inspected after
a failure; `make up` and `make down` remove it.

After a failure, read the instance's log before starting another run,
which removes it: `podman logs cornelia-hull-art-e2e-app-1` (and
`…-e2e-queue-1`). An exception in the application is a line with
`e2e.ERROR` and its stack trace. The lines with `[200]:` are files the
server sent by itself; a request the application answered is logged as
`[METHOD] URI:` without its status, so a 500 shows only as its
`e2e.ERROR` line.

There is no longer a way to run the tests against the dev site or the Vite
dev server, and `make e2e-build` is gone: every run uses compiled assets.

## The browser-testing instance

Four containers behind the Compose profile `browser`, so `make up` never
starts them: `e2e-app` (PHP's built-in server with Laravel's router, port
8100), `e2e-queue`, `e2e-scheduler` and `e2e-mail`. They use the dev
image and the project folder, and are kept apart from development in
everything that holds state:

| Kept separate          | How                                                                                                                                                                                                                                                                                               |
| ---------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Configuration, secrets | `APP_ENV=e2e` makes Laravel read the committed `.env.e2e` instead of `.env`. No `${VAR}` from Doppler is passed to these containers, so no Doppler value and no Stripe key reaches them                                                                                                           |
| Application key        | Generated at every start into the instance's storage (`storage/e2e-app.key` on its volume); every process in the instance reads it from there. Never in git or the project folder                                                                                                                 |
| Database               | `cornelia_e2e_test`, through the account `cornelia_e2e`, which has rights on that database only. Sessions, cache, queue and failed jobs are tables in it                                                                                                                                          |
| Storage and uploads    | `storage/` is the named volume `cornelia-hull-art-e2e-storage` in these containers. The relative link `public/storage` therefore resolves to that volume inside them, and to the dev `storage/` in the dev containers                                                                             |
| Framework caches       | `bootstrap/cache` is an empty tmpfs per container, so the instance never reads a config or route cache the dev app wrote                                                                                                                                                                          |
| Assets                 | The instance ignores `public/hot`, so it serves `public/build` even while the dev Vite server runs. The gate test "serves compiled assets" checks this                                                                                                                                            |
| Cookies and cache keys | Session cookie `cornelia_e2e_session`, cache prefix `cornelia-e2e-cache-`. Browsers share cookies between ports of one host, so the names keep them apart from the dev site's                                                                                                                     |
| Queue and scheduler    | `e2e-queue` and `e2e-scheduler` work on the instance's database; the dev `queue` and `scheduler` never see its jobs, and the other way round                                                                                                                                                      |
| Mail                   | `e2e-mail`, a Mailpit of its own: SMTP on 1026, API and inbox on 8026, both on `127.0.0.1` inside the stack only. It keeps mail in memory and relays nothing; it is emptied with every run. Tests can read it through its API at `E2E_MAILPIT_URL` (`http://127.0.0.1:8026`, API under `/api/v1`) |

### Safety checks

Enforced in code, not by convention:

- In the `e2e` environment the application refuses to boot (no request,
  no command, so no `migrate:fresh` or `db:wipe` either) unless every
  database connection it uses for data, sessions, cache and queue names a
  database ending in `_test`, and its storage root carries the marker
  `storage/.e2e-storage` (`app/Testing/BrowserTestingInstance.php`).
- `php artisan e2e:reset` runs only in the `e2e` environment, repeats
  those checks, and empties only local disks that lie inside the storage
  root.
- `containers/e2e/entrypoint.sh` refuses to start unless `storage/` and
  `bootstrap/cache` are the instance's own mounts. Only then does it
  write the storage marker.

### Fixtures

`e2e:reset` runs the seeders listed in
`app/Console/Commands/ResetBrowserTestingInstance.php` (today the
`DatabaseSeeder`). Browser-test fixtures, such as a user per role to sign
in with, are added there.

## Where things go

Everything generated lands under `storage/app/browser/`, which git ignores:

| Path                                     | Contents                                                              |
| ---------------------------------------- | --------------------------------------------------------------------- |
| `storage/app/browser/runs/{run}/results` | Traces and failure screenshots of one run                             |
| `storage/app/browser/runs/{run}/report`  | HTML report of one run; open `index.html` in a browser                |
| `storage/app/browser/screenshots/`       | Output of `make screenshots`, named `{page}--{theme}--{viewport}.png` |

Each run prints its folder at the end. Run folders are named by start time;
the ten newest are kept.

To keep a screenshot as durable reference material, copy it deliberately
into `docs/` and commit it. Do not commit the output folders.

## How it is set up

- `compose.yaml`: the `e2e-*` services and the `browser` service, all
  behind the profile `browser`. The browser uses the official image
  `mcr.microsoft.com/playwright`, which carries Chromium and its system
  libraries, and joins the stack's shared network namespace, so it reaches
  the instance at `http://localhost:8100`. Port 8100 is also published on
  `127.0.0.1` through the `db` service, like the other ports
  (`E2E_PORT` overrides it); that takes effect the next time `make up`
  recreates the stack.
- The run script starts the instance with `--no-deps`, so it can never
  restart or recreate the dev stack's `db` container.
- The test runner is the `@playwright/test` dev dependency in
  `node_modules`.
- **The image tag and the `@playwright/test` version must match exactly.**
  Change them together: `package.json`, `compose.yaml` and `Makefile`. CI
  checks that they agree.

## Resources

- The browser image is about 2.6 GB on disk, fetched once into Podman's
  storage on first use.
- A full run uses a few hundred megabytes of memory per worker. If the
  machine struggles, pass `ARGS="--workers=2"`.
- A test has 60 seconds (`playwright.config.ts`, `D-236`); a few long
  ones give themselves more. With eight workers the processor, not
  memory, is what runs short: a whole run takes 16 to 27 minutes on the
  owner's machine depending on what else it is doing.
- **No request to the instance should take long.** `e2e-app` is PHP's
  built-in server with four workers. A connection belongs to the worker
  that accepted it, and a worker answers one request at a time, so a
  browser connection opened to a worker and not yet used waits for
  whatever that worker is doing. One request of 80 to 110 seconds (all
  the sample pieces at once) made a test beside it spend its whole budget
  on one page load, twice in six runs. The samples are now made four per
  request (`public-samples.ts`). Keep any new fixture to a few seconds a
  request.

## Viewports

| Project   | Size                       | Stands for         |
| --------- | -------------------------- | ------------------ |
| `desktop` | 1440 × 900                 | Laptop and desktop |
| `tablet`  | 820 × 1180                 | Tablet, portrait   |
| `mobile`  | Pixel 7 (412 × 915, touch) | Phone              |

All three run Chromium. Firefox and WebKit are a separate, opt-in run
([below](#firefox-and-webkit)).

## Writing tests

Tests live in `tests/Browser/*.spec.ts`. `support.ts` provides:

- `themes` and `themed(path, theme)` to run a page in each theme.
- `watchForProblems(page)`, which collects console errors, uncaught
  exceptions and failed requests so a test can assert there were none.
- `settle(page)`, which waits for fonts and eagerly loaded images.

Guidelines:

- Assert behaviour and meaning: roles, names, states, what the user can do.
  Avoid pixel values and incidental class names.
- Exercise interactive components with the keyboard as well as the pointer.
- If viewport does not matter to a test, run it on one project only.
- Tests run in parallel and the database is reset only between runs: each
  test creates what it needs under names of its own and does not rely on
  another test's data.
- A test that passes once is not yet stable. Run it with
  `ARGS="--repeat-each=5"` before committing.

`screenshots.spec.ts` is not a behaviour test and is excluded from
`make e2e`; it only runs through `make screenshots`.

`guide-screenshots.spec.ts` is the same kind of thing for the
[guide](guide/README.md): it runs only through `make guide-screenshots`
(`playwright.guide.config.ts`: one test at a time, a laptop window 1280
wide and a phone 390 wide) and writes into `docs/guide/images/`, which is
committed (`D-156`). It makes its own pieces under made-up names with
pictures drawn in code. Nothing real may appear in those pictures: no
photograph of artwork, no real person or address, no code, token or
sign-in link. Look at each picture before committing a retake.

The shop chapters' pictures come from the last group in that file, "the
shop", which runs in the laptop window only. It turns the shop on for the
instance and off again afterwards, writes its own shipping, returns and
privacy pages, and plays its buyers and requesters itself: made-up people
at `example.com` addresses who pay on the fake gateway's test payment
page with that page's made-up address. Quote links are read from the
e2e instance's own mail catcher and never appear in a picture. The file
keeps no trace, screenshot or video of its own, so a failed run leaves
nothing behind that shows a link. `shot()` hides the editor's bar for the
laptop pictures of a part taller than the window (`bar: false`), because
the bar would otherwise be drawn across the picture.
`make guide-screenshots ARGS='--project=guide -g "the shop"'` retakes the
shop pictures alone.

### The automated accessibility check

`public-a11y.spec.ts` and `a11y-studio.spec.ts` run
[axe-core](https://github.com/dequelabs/axe-core) (Deque's
`@axe-core/playwright`, a development dependency only, never shipped) on
every kind of public page and on the studio's main screens, against WCAG
2.2 levels A and AA. `accessibilityFindings(page)` in `a11y-support.ts`
runs it on the page as it is at that moment and returns one line per
failing element; a test expects that list to be empty.

- **It supplements a person; it does not replace one.** A program finds
  missing names, wrong roles and ARIA, contrast and landmarks: roughly a
  third of what WCAG asks. Whether the keyboard order makes sense, whether
  a screen reader says something useful, whether a description describes:
  only a person with a keyboard and a screen reader can tell. Passing this
  check is not an accessibility pass.
- **Check a state, not a moment.** Open the dialog, send the form empty,
  then check. The public pages are checked with reduced motion and once
  the page is whole (`whole()`): a part still fading in has no contrast to
  measure.
- **Public pages:** each theme on the laptop window (the themes change
  every colour), the first theme on the phone (layout and menu differ).
  **Studio:** laptop and phone, as the owner.
- **A finding whose repair would change how the site looks is not
  repaired in passing.** It is recorded in
  [project-status.md](project-status.md) and listed in the spec's `known`
  table by rule and element, with where it is recorded. Only that rule on
  that element is let through: the same rule elsewhere, and any other rule
  there, still fails. Remove the entry when the finding is repaired. A
  missing name, role or label is repaired, never listed.
- They run in `make e2e`, not in the CI gate: see
  [Continuous integration](#continuous-integration).

### Keeping parallel tests apart

The suite runs in parallel, and everything on the instance is shared. Each
rule below exists because breaking it caused a real failure.

- **Sessions.** Global set-up signs in each fixture account once, through
  the real form. Take `test` from `tests/Browser/auth.ts` with
  `storageState: signedInAs(role)`, or use `newSignedInContext()`: each
  test then gets its own copy of the signed-in session, from
  `POST /e2e/fixtures/session/copy`, which exists only on the instance and
  only copies a session that is already signed in. Never use plain
  `@playwright/test` with a saved session: two tests on one session lose
  each other's validation errors.
- **Signing in.** A test that signs in, is refused, signs out or signs in
  again makes a person of its own with `createPerson()`. Never use a
  fixture account for that: sign-in is limited per address and per person,
  and each code is accepted once.
- **Console and network problems.** `watchForProblems(page, { expected })`
  in `tests/Browser/support.ts` is the only filter. It leaves out the
  responses a test lists as expected, and a font cancelled because its page
  was being left. Specs do not add filters of their own.
- **Site settings and subjects.** A test that changes them takes the lock
  in `tests/Browser/settings-lock.ts` and the settings are put back
  afterwards.
- **The Contact form.** `public.setup.ts` puts the Contact page on the
  site once per run. A test writes as a visitor of its own
  (`contact-support.ts`). The form refuses anything sent within three
  seconds of its page being made, which a test does: send with
  `sendUntilTaken()`, which presses Send again after that refusal and no
  other. The contact address is a site setting, so only
  `public-contact-mail.spec.ts` sets it, under the settings lock; while
  it is set, other tests' messages are emailed there too, so find an
  email by its visitor's name (`latestMessageTo(…, { containing })`).
- **The shop.** Turning it on changes every public page (the cart link,
  the prices), and every other test expects the site as it is with the
  shop off. So the shop's tests are files named `shop-*.spec.ts` in
  projects of their own (`shop-desktop`, `shop-tablet`, `shop-mobile`),
  which start only after every other project has finished:
  `shop.setup.ts` turns the shop on with the fake gateway and a $15
  shipping rate, and `shop.teardown.ts` turns it off. They pay at the
  test payment page; no money moves and every buyer is made up. Each
  test makes a piece of its own to buy (`makePiece()` in
  `shop-support.ts`) and never buys a sample. No shop test saves a site
  setting. To run one file without the whole suite before it:
  `make e2e ARGS="--project=shop-desktop --no-deps tests/Browser/shop-buy.spec.ts"`
  (each file turns the shop on again itself). What the site is like with
  the shop off is `public-shop-off.spec.ts`, in the public projects.
- **Made to order.** A series on the site adds "Made to order" to every
  page's menu, which the tests of the other projects do not expect. So
  every test that needs a series is a shop test
  (`shop-made-to-order.spec.ts`, and parts of `shop-a11y.spec.ts` and
  `shop-motion.spec.ts`), and makes its own with `makeSeries()` or
  `animals()` in `shop-support.ts` (`POST /e2e/fixtures/shop/series`:
  generated photographs, styles, and which photographs show which
  style). Made to order with the shop off is looked at in
  `shop.teardown.ts`, after the shop is closed, for the same reason.
  "Offer made to order" (Site settings) is switched off and on again
  there too, last of all: off takes every series off the site, which no
  shop test expects, and nothing else is running by then. The list with
  no series on the site is looked at in `public-empty.spec.ts`, before
  any series exists. The
  studio's series editor is driven in `shop-made-to-order.spec.ts` too,
  since putting its series on the site changes the menu. A refused note
  is tried with `xxx`, an entry of `config/shop.php`'s `notes.refused`.
  The spec writes full-page pictures of its screens at each width to
  `storage/app/browser/screenshots/made-to-order/` (not in git).
- **Requests and quotes.** `shop-requests.spec.ts`. The shop fixture
  (`PUT /e2e/fixtures/shop`) turns "Take commission requests" on and off
  with the shop, since it adds "Commissions" to every page's menu. Each
  test sends its own request through the real form as a made-up
  requester (`requester()`), finds it in the studio by her name under
  `/studio/requests?show=all` (newest first), and reads the invitation
  from the test instance's mail catcher (`latestEmailTo(…, { containing
  })`). A request form sent within a few seconds of its page being made
  is asked to be sent again, as the Contact form is: `sendRequest()`
  presses again after that refusal and no other. A quote's address is a
  secret: open it with `openQuote()`, which, like `openSecretLink()`,
  does not use `page.goto` (the report would name the address). The
  spec writes full-page pictures of its screens at each width to
  `storage/app/browser/screenshots/requests/` (not in git).
- **A visitor in a signed-in test.** A context made with
  `browser.newContext()` in a test that starts signed in inherits that
  session. For a visitor pass
  `{ storageState: { cookies: [], origins: [] } }`.
- **Left behind.** `watchShop()` excuses pictures and scripts, as well
  as fonts, that were cancelled by a page load begun after they were
  asked for. Nothing else is excused.
- **Going to the payment page.** That is a whole new page, which Inertia
  asks for with the answer 409 (`Inertia::location`); `watchShop()` in
  `shop-support.ts` lists those four addresses as expected (the cart's
  "Check out", the test payment page, "Go to the payment page" on an
  order, and "Pay for this" on a quote). The page
  being left may still be fetching a small picture, which the browser
  then cancels and `watchForProblems` reports: `checkOut()` and `open()`
  wait for the pictures first (`pictures()`), and a test does the same
  before any other press that leaves for the payment page.
- **Waiting.** When the application has to finish a sequence of requests,
  wait for the specific request and its answer, not for a fixed time. The
  save queue re-sends an unanswered save unchanged before it sends newer
  changes.
- **Repeats.** Emailed links are limited to 60 a minute per network
  address; a run uses about 10 a minute per repeat, which bounds
  `--repeat-each`.
- **Photo uploads.** Uploads are limited per minute for each network
  address, and every test shares one. The instance raises the limit
  (`.env.e2e`, `D-155`), because a spec with uploads repeated five times
  was refused by it. A refused upload shows as “This photo has not arrived
  yet”.
- **A picture that has just been prepared.** When “Preparing…” goes, the
  editor only then asks for the picture's file. Measuring the picture
  before it has arrived finds no shape, and reloading or leaving the page
  cancels the request, which `watchForProblems` reports. Wait until the
  picture is drawn (`waitUntilPrepared()` in `pages-pictures.spec.ts`
  does) before measuring it or leaving the page.
- **Dragging a photo.** Use `dragPhoto()` in `artwork-support.ts`, not
  `locator.dragTo()`: the photo tiles are taller than half the window, so
  the target is usually out of view, and `dragTo` then drags nothing. The
  helper holds the photo at the window's edge until the page has scrolled,
  as a person must. The page keeps moving while the photo is held: the
  helper drops only where the target is at that moment.
- **Pressing something that is still opening.** When a press finds its
  target covered, Playwright tries again, and from the second try on it
  scrolls the page itself to get at the target (its lower edge to the
  window's, then its middle, then its top). A test that checks where the
  page is scrolled must therefore press only what has finished opening.
  The theme picker's pill grows out of its dot behind a clip; `opened()`
  in `public-theme-picker.spec.ts` waits for that to end. Before it, "the
  scroll stays where it was" failed now and then on a busy machine, by
  the 62 px that brought a look's lower edge to the window's.

## Firefox and WebKit

`make e2e-browsers` runs a focused selection in Firefox and then in WebKit
(`ENGINES="webkit"` for one): every public page's test, and the studio
journeys most likely to differ between engines (signing in, a piece with
photographs including upload and drag and drop, a page, the save states,
the accessibility check, the keyboard focus after dialogs and actions, a
page that cannot be shown, and the home page of an empty site, whose line
of phrases is laid out with container units). Both engines are already in
the browser image;
nothing is installed. It is never part of `make e2e` or of CI.

- `playwright.browsers.config.ts` holds the selection. One engine per run,
  named in `E2E_ENGINE`, each on a freshly reset instance; the projects
  keep the names `desktop`, `public-desktop` and `public-mobile`, because
  tests choose where they run by those names. WebKit also runs the public
  pages as an iPhone; Firefox has no phone emulation in Playwright.
- **Playwright's WebKit is not Safari.** It is the WebKit engine built for
  Linux, without Apple's font rendering, media and form controls, the
  address bar that changes the window's height, or iOS's handling of the
  keyboard and of touch. It finds engine differences early. Real Safari,
  on a Mac and on an iPhone, must still be used before launch.
- A test skipped or changed for an engine says why at the skip. Today:
    - The passkey test needs the virtual authenticator of Chromium's
      DevTools protocol; Playwright has none for Firefox or WebKit.
    - The accessibility check does not run in Firefox: axe and Playwright's
      Firefox crash the page, cause not known (`firefoxCrashes` in
      `a11y-support.ts` has what was seen). No page crashes without axe.
    - Playwright cannot make Firefox a phone, so the phone-sized tests of
      the empty site are skipped there.
    - Only Playwright's Chromium scrolls the page while a photo is held at
      the window's edge; its Firefox and WebKit do not. `dragPhoto()`
      makes the window tall enough there, so taking, dropping and the new
      order are tested and scrolling with a photo in hand is not. That
      real Firefox and Safari scroll then is believed, not checked.
    - Unexplained, not resolved: "leaving while a photo is still being
      sent" is skipped in WebKit. There the photo reached the server empty
      in 4 or 5 runs of 12, only when a link had been pressed and refused
      while the test held the upload; never in Chromium or Firefox.
      Whether WebKit or Playwright's hold loses the file is not known. To
      be tried in real Safari: start a large photo, press "All pieces",
      choose to stay, and see that the photo arrives.
      Seen again on 10 December 2026 in a test that is not skipped, the
      one that begins "the wizard: a double click starts one piece" in
      `artwork.spec.ts`, which also holds an upload while a leave is
      refused: once in two WebKit runs the released photo never arrived.
      Left running, so the next occurrence is seen.
      Narrowed on 11 December 2026, with that test alone in WebKit: ten
      times with four at once, 5 failed (the first four, started
      together, all of them); six times one at a time, none failed. So
      one page holding one upload delivers it; the photo is lost when
      several WebKit pages hold uploads at the same moment. That points
      at the held requests of the test engine more than at the site, but
      it is not a cause, and the check in real Safari stands.
    - The two tests that rely on a trusted device are skipped in WebKit:
      its cookie is `Secure`, and WebKit keeps such a cookie only over
      HTTPS, where Chromium and Firefox also keep it for
      `http://localhost`. To be checked in real Safari on staging.
- Found by the final refinement's run on 11 December 2026, and settled
  without skipping anything:
    - **A defect, in every engine; seen first in Firefox.** A sideways
      drag across a one-photograph tile let go outside the tile left the
      tile believing it had been dragged, so the next press on its name,
      or Enter, did not open the piece. Firefox showed it because a
      keyboard's click there has `detail` 1 (0 in Chromium and WebKit),
      so the rule meant to let the keyboard through did not. The tile now
      forgets a drag at the next key or press (`useDragIsNotAClick`); the
      test presses the name after such a drag.
    - **Where text may be selected** is inherited: an element says `auto`
      and takes its parent's `none`. Chromium reports the inherited
      value in the element's own computed style; Firefox and WebKit report
      `auto`. The home page's test reads up the tree, and drags across the
      line above the title as well as the title, which selects nothing in
      all three.
    - **Heights in pixels differ by engine and window.** WebKit's phone is
      393 pixels wide, Chromium's 412, and the fonts differ, so the same
      four footer links make a different number of rows. The footer test
      tells a plain footer by its having nothing over its words but its
      low floor, not by a height.
    - **A picture is fetched as it nears the window**, and how near is the
      engine's choice: the test of the home page's picture sizes brings
      each picture into view before asking whether it has loaded.
    - **Headless WebKit in the test container may draw three or four
      frames a second while it is busy.** The photograph's sweep still
      runs its length (its amount went 0.08, 0.95 over about 700 ms), but
      a test that looked once a frame could see only its start and end.
      The sweep test now watches every amount the tile writes.
- A failure here is one of three things: a defect in the application in
  that engine (repair or record it), a test written to Chromium's
  behaviour (make it engine-neutral, or skip it for that engine with the
  reason), or not yet understood. A failure that passes when run again is
  not thereby understood.

## Continuous integration

The `browser` job in `.github/workflows/ci.yml` is the browser gate. It
runs the tests tagged `@gate`, on Chromium, with one retry (`CI` is set,
which also turns on `forbidOnly`). To add a test to the gate, give it the
tag:

```ts
test('name', { tag: '@gate' }, async ({ page }) => {
    // ...
});
```

Add only tests that are fast and have never been flaky. Today the gate is
the smoke tests.

The accessibility check is not in the gate (7 December 2026). The public
pages' half needs the sample pieces, whose making takes a minute or two
that the gate, which is the smoke tests, does not otherwise spend. And the
specs are new: a test earns its place in the gate
by a record of never having failed for no reason, which these do not have
yet. They run in every `make e2e`. The studio half needs no samples and
takes seconds; it is the candidate for the gate once it has that record.

CI runs on GitHub's Ubuntu 24.04 runners, not Podman, but follows the
local instance wherever it can: the same `.env.e2e` (through
`APP_ENV=e2e`), a MariaDB service with the same database, account and
password, a Mailpit service on the same ports, the same storage marker and
key file, the same build, `e2e:reset` and server command, and the
Chromium of the pinned `@playwright/test`. On failure it prints each failing test's
error and the instance's logs, with tokens in addresses hidden. Nothing is
uploaded as an artifact: traces and reports can hold sign-in links,
cookies and codes, and the repository is public (`D-107`).

Differences from local runs: storage is the CI checkout's own `storage/`
(the job is thrown away afterwards), the services run as plain processes,
and the browser is installed with `npx playwright install` rather than
taken from the image.

`make e2e-gate` runs the same selection locally. The gate checks the
application with compiled assets and debug off; it says nothing about the
production host.
