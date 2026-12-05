# Browser testing

Pages are checked in a real headless browser with
[Playwright](https://playwright.dev). The browser runs in its own container
beside the dev stack. Nothing is installed on the host and nothing is added
to the app image.

## Commands

The dev stack must be up (`make up`).

| Command                                                        | Does                                                                                                                                                   |
| -------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `make e2e`                                                     | Runs every browser test on three viewports                                                                                                             |
| `make e2e ARGS="tests/Browser/smoke.spec.ts --project=mobile"` | Passes options through to Playwright: a file, a project, `-g "name"`, `--repeat-each=3`                                                                |
| `make e2e-build`                                               | Builds the assets, pauses the Vite container and runs the smoke tests against the compiled files, then restarts Vite. `ARGS` replaces the default file |
| `make screenshots`                                             | Writes a full-page screenshot of each styleguide page, theme and viewport                                                                              |
| `make browser-image`                                           | Fetches the browser image if it is missing; the two commands above do this for you                                                                     |

## How it is set up

- `compose.yaml` has a `browser` service behind the Compose profile
  `browser`, so `make up` never starts it. It uses the official image
  `mcr.microsoft.com/playwright`, which carries Chromium and its system
  libraries.
- The service joins the dev stack's shared network namespace, so the
  browser reaches the site at the same address you do,
  `http://corneliahull.localhost:8000`, against the live dev server.
- The project is mounted at `/app`. The test runner is the
  `@playwright/test` dev dependency in `node_modules`.
- **The image tag and the `@playwright/test` version must match exactly.**
  Change them together: `package.json`, `compose.yaml` and `Makefile`.

## Resources

- The browser image is about 2.6 GB on disk, fetched once into Podman's
  storage on first use.
- A full `make e2e` run uses a few hundred megabytes of memory per worker.
  If the machine struggles, pass `ARGS="--workers=2"`.

## Where things go

Everything generated lands under `storage/app/browser/`, which git ignores:

| Path                               | Contents                                                              |
| ---------------------------------- | --------------------------------------------------------------------- |
| `storage/app/browser/screenshots/` | Output of `make screenshots`, named `{page}--{theme}--{viewport}.png` |
| `storage/app/browser/results/`     | Traces and failure screenshots from the last test run                 |
| `storage/app/browser/report/`      | HTML report of the last test run; open `index.html` in a browser      |

To keep a screenshot as durable reference material, copy it deliberately
into `docs/` and commit it. Do not commit the output folders.

Screenshots and traces capture whatever is on screen. Never run browser
tests against pages showing real customer data or secrets.

## Viewports

| Project   | Size                       | Stands for         |
| --------- | -------------------------- | ------------------ |
| `desktop` | 1440 × 900                 | Laptop and desktop |
| `tablet`  | 820 × 1180                 | Tablet, portrait   |
| `mobile`  | Pixel 7 (412 × 915, touch) | Phone              |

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
- A test that passes once is not yet stable. Run it with
  `ARGS="--repeat-each=5"` before committing.

`screenshots.spec.ts` is not a behaviour test and is excluded from
`make e2e`; it only runs through `make screenshots`.

## Continuous integration

Browser tests are not yet part of CI. They run against the dev stack, and
CI does not start one. The owner requires a basic, reliable browser gate in
CI by the end of Phase 3; the proposal is in the
[Phase 3 plan](plans/phase-3-studio-and-catalog.md#10-test-strategy). The
job will need: a MariaDB service, built assets, the app served with
`php artisan serve`, and the tests run inside the same Playwright image
used locally with `PLAYWRIGHT_BASE_URL` set. `playwright.config.ts` already
reads that variable and switches on retries and `forbidOnly` when `CI` is
set.

`make e2e-build` checks compiled assets only. The app still runs in the dev
container with debug on; it says nothing about the production host.
