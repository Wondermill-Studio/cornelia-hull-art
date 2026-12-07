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
| `make screenshots`                                             | Writes a full-page screenshot of each styleguide page, theme and viewport               |
| `make guide-screenshots`                                       | Retakes the pictures in the [guide](guide/README.md) into `docs/guide/images/`          |
| `make browser-image`                                           | Fetches the browser image if it is missing; the commands above do this for you          |

All four test commands take the same path (`containers/e2e/run.sh`):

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

## Viewports

| Project   | Size                       | Stands for         |
| --------- | -------------------------- | ------------------ |
| `desktop` | 1440 × 900                 | Laptop and desktop |
| `tablet`  | 820 × 1180                 | Tablet, portrait   |
| `mobile`  | Pixel 7 (412 × 915, touch) | Phone              |

All three run Chromium.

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
