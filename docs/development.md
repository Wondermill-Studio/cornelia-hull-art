# Development environment

Everything the project needs lives in this directory. The dev stack runs in
rootless Podman containers; secrets come from Doppler at start-up.

## Host requirements

These are the only things installed outside the project. Anything added to
this list must be agreed before it is installed.

| Tool                         | Why                                                      | Notes                                         |
| ---------------------------- | -------------------------------------------------------- | --------------------------------------------- |
| Podman 5, rootless           | Runs the containers                                      | Must be rootless; see "File ownership"        |
| A compose provider           | `podman compose` delegates to it                         | `docker-compose` v2 or `podman-compose`       |
| `podman.socket` user service | The `docker-compose` provider talks to Podman through it | `systemctl --user enable --now podman.socket` |
| Doppler CLI                  | Injects secrets                                          | `doppler login`, then `doppler setup` here    |
| `make`                       | Task runner                                              |                                               |
| lefthook                     | Optional: git hooks                                      | `make hooks`                                  |

`make doctor` checks the required ones and changes nothing.

Not required: `aardvark-dns`. Podman needs it for container-name DNS, so the
stack is built to work without it (see "Networking").

## Services

`make up` starts six containers defined in `compose.yaml`:

| Service     | Role                                                                            |
| ----------- | ------------------------------------------------------------------------------- |
| `db`        | MariaDB 11; also owns the shared network namespace and published ports          |
| `app`       | `php artisan serve`; installs dependencies, links storage and migrates on start |
| `vite`      | Vite dev server with hot reload                                                 |
| `queue`     | `php artisan queue:work`                                                        |
| `scheduler` | `php artisan schedule:work`                                                     |
| `mailpit`   | Catches all outgoing mail                                                       |

`app`, `vite`, `queue` and `scheduler` share one image, built by `make image`
from `containers/app/`. Rebuild it after changing anything in that folder.

Behind the Compose profile `browser`, and so never started by `make up`, are
the browser tests' own services. `make e2e`, `make e2e-gate` and
`make screenshots` start them; `make up` and `make down` remove them. See
[browser-testing.md](browser-testing.md).

| Service         | Role                                                                                 |
| --------------- | ------------------------------------------------------------------------------------ |
| `e2e-app`       | The browser-testing instance, port 8100; same image, isolated data and configuration |
| `e2e-queue`     | Its queue worker                                                                     |
| `e2e-scheduler` | Its scheduler                                                                        |
| `e2e-mail`      | Its own Mailpit, reachable inside the stack only                                     |
| `browser`       | Playwright and Chromium; runs the tests against `e2e-app`                            |

### Start-up

`containers/app/entrypoint.sh` prepares the project in the `app` service only:
install Composer and npm dependencies if missing, create the storage link,
run migrations. Each step is safe to repeat. If a step fails the container
stops and the error is in `make logs`; nothing is skipped silently. The other
services wait for `app` to report healthy.

### Networking

All services share the `db` container's network namespace, like a Podman pod.
They reach each other on `127.0.0.1` (`DB_HOST`, `MAIL_HOST`), and every
published port is declared on `db`. No project network is created.

The site's address is `http://corneliahull.localhost:8000`. Names ending in
`.localhost` resolve to the local machine on their own, in WSL and in
Windows browsers alike, so no hosts-file entry is needed. `APP_URL` (Doppler)
and the Vite dev server both use this name; plain `localhost:8000` still
answers but generated links point at the name.

Ports bind to `127.0.0.1` only. Override them with `APP_PORT`, `VITE_PORT`,
`MAILPIT_UI_PORT`, `DB_FORWARD_PORT` or `E2E_PORT` (the browser-testing
instance, `http://localhost:8100`) if one is taken.

### Data

| Data                                   | Where                                                                    |
| -------------------------------------- | ------------------------------------------------------------------------ |
| Database                               | Podman volume `cornelia-hull-art-db-data`                                |
| Uploads, logs, caches                  | `storage/` in the project                                                |
| Browser-testing instance: storage, key | Podman volume `cornelia-hull-art-e2e-storage`, mounted as its `storage/` |
| Browser test output                    | `storage/app/browser/` in the project                                    |
| Dependencies                           | `vendor/` and `node_modules/` in the project                             |
| Tool caches                            | `/tmp/home` inside each container; discarded with it                     |

`make down` keeps both volumes. To start from an empty database:
`make fresh`, or remove the volume with
`podman volume rm cornelia-hull-art-db-data` while the stack is down. The
browser-testing volume needs no care: every browser test run empties it.

### File ownership

Containers run as their own root user, which rootless Podman maps to your
host user, so files they write into the project stay yours. Do not run the
stack with rootful Podman or Docker: those files would become root-owned.

### Storage link

`public/storage` is a relative link (`../storage/app/public`), created with
`php artisan storage:link --relative`. It resolves the same on the host, in
the container and on the production server, and it is not committed.

## Database

MariaDB everywhere, to match Hostinger: the dev stack, the tests and CI all
use the `mariadb:11` image. SQLite is not used.

| Database            | Used by                                                                                                                                         |
| ------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `cornelia`          | The dev site                                                                                                                                    |
| `cornelia_test`     | PHP tests; created by `make test`, wiped on every test run                                                                                      |
| `cornelia_e2e_test` | The browser-testing instance; created by `make e2e`, wiped and reseeded on every run. Its account, `cornelia_e2e`, can reach this database only |

`phpunit.xml` forces the test database and `tests/TestCase.php` refuses to
run against any database whose name does not end in `_test`, so tests cannot
touch dev data. The browser-testing instance applies the same rule in code
at every start and before every reset (see
[browser-testing.md](browser-testing.md#safety-checks)).

## Accounts

No account is ever seeded. Roles and permissions are created by
`make seed` (safe to repeat). The first owner is created by hand; everyone
else is invited from the studio.

### Exploring the studio locally

Nothing here resets the database. Do not use `make fresh`: it drops
everything.

1. **Start the stack and bring the database up to date.**

    ```sh
    make up
    make migrate
    make seed
    ```

    `make migrate` only adds what is missing. `make seed` adds the roles,
    the three collections, the four subjects and the two system pages if
    they are not there.

2. **Create your owner account**, if there is none yet.

    ```sh
    make shell
    php artisan studio:create-owner
    ```

    It asks for a name, an email address and a password in the terminal,
    and refuses to run without one. It then prints a **set-up link**, good
    for 72 hours and usable once. The link is shown only there; it is not
    logged. If it expires, or the account already exists without a second
    step, `php artisan studio:set-up-link` prints a new one.

3. **Finish setting up how you sign in.** Open the set-up link in your
   browser, then sign in at
   <http://corneliahull.localhost:8000/login> with the address and password
   you chose. The password alone works only in the browser that has just
   opened the link. You are taken to "Set up a second step for signing
   in": choose a passkey (Windows Hello, Touch ID or a security key) or an
   authenticator app. With the app you are shown recovery codes once; keep
   them.

4. **Mail.** Every email the site sends locally is caught by Mailpit at
   <http://corneliahull.localhost:8025>: invitations, set-up links after a
   reset, password resets, and the notices about your account. Nothing
   leaves the machine. To try an invitation, invite an address from
   People, open the email in Mailpit and follow its link in a private
   window.

    `MAIL_ONLY_TO` is for a staging site that sends real mail: a list of
    the only addresses the site may write to, separated by commas
    (`owner@example.com, artist@example.com`). Everyone else is taken
    off each email, an email left with nobody is not sent, and the log
    says so without the address. Leave it empty locally and in
    production. A list with a mistake in it lets fewer people through,
    never more; see `App\Security\MailOnlyTo` and
    [staging-plan.md](staging-plan.md#4-mail).

### Where things are

| Address                    | What                                                     |
| -------------------------- | -------------------------------------------------------- |
| `/login`                   | Sign in                                                  |
| `/studio`                  | Studio home                                              |
| `/studio/made-to-order`    | Made-to-order series: styles, photos, how each is bought |
| `/studio/pages`            | Pages: edit About and Contact, add, publish, trash       |
| `/studio/site-settings`    | The look of the site, home page words, subjects          |
| `/studio/people`           | Invite, roles, turn accounts off, reset a second step    |
| `/studio/activity`         | Who changed what                                         |
| `/studio/account/profile`  | My account: name, email address, password, second step   |
| `/studio/reference`        | The studio's form parts, for reference                   |
| `/styleguide/home?theme=…` | A sample home page in each look (not in production)      |

All under <http://corneliahull.localhost:8000>.

### Sample artwork

There is no real artwork in the repository. To see the public site and
the studio with something in them:

```sh
make shell
php artisan demo:artwork            # 24 sample pieces, painted in code
php artisan demo:artwork --remove   # moves them to the trash again
```

It is not part of `make seed`, refuses to run in production and touches
only the pieces it made. Prices show on the public site exactly when the
shop is turned on in Site settings (`D-131`); it is off by default.

### Sample made-to-order series

The archive holds no made-to-order series, so `make demo-catalog` makes
none. To see the made-to-order pages with something in them:

```sh
make demo-series                    # three sample series, painted in code
make demo-series ARGS="--remove"    # moves them to the trash again
```

It makes "Sample felted farm animals" (bought directly, three styles, one
of which costs more, takes a note), "Sample pet portrait stones" (asked
for first) and "Sample painted ornaments" (no styles, no note). It is a
separate command on purpose: it adds to what is there, touches only the
series it made (marked `demo:series:` in `series.source_ref`), never
changes one that already exists, and refuses to run in production. The
pages are at `/made-to-order`; prices and "Add to cart" show while the
shop is turned on in Site settings. In the studio they are under "Made to
order".

Words a buyer's note may not contain are listed in `config/shop.php`
(`shop.notes.refused`); `SHOP_NOTES_ALSO_REFUSED` adds more, separated
by commas, without a change of code. They match whole words only.

### Contact form and search engines

The Contact form exists only while the Contact page is on the site:
publish it in the studio (Pages) to see `/contact` and "Ask about this
piece". Messages are listed in the studio under Messages. The email to
the studio goes to the contact address in Site settings, through the
queue (`make up` runs a worker) and into Mailpit.

| Setting                               | Default               | Meaning                                                     |
| ------------------------------------- | --------------------- | ----------------------------------------------------------- |
| `SITE_INQUIRY_MIN_SECONDS`            | 3                     | A form sent sooner after its page was made is asked again   |
| `SITE_INQUIRY_STAMP_HOURS`            | 24                    | A form older than this is given a new time and asked again  |
| `SITE_INQUIRIES_PER_ADDRESS_PER_HOUR` | 5                     | Messages from one network address in an hour                |
| `SITE_INQUIRIES_PER_DAY`              | 100                   | Messages from everyone in a day                             |
| `SITE_INQUIRY_NOTICES_PER_DAY`        | 20                    | Emails to the studio about messages in a day (`D-147`)      |
| `SITE_ALLOW_INDEXING`                 | on in production only | Off: `/robots.txt` turns crawlers away, pages say `noindex` |

`/robots.txt` and `/sitemap.xml` are routes (`routes/crawlers.php`), not
files: do not add either to `public/`.

### Real artwork for local evaluation

To judge the public site with real work in it, one command fills your
local copy from the artwork archive (`D-138`). The archive is outside the
project and is never written to: it is mounted **read-only** into one
short-lived container for the length of the command. `make up` is not
changed, and nothing about the host's mounts is.

```sh
# Give the folder that holds Catalog, Production-Ready and the rest.
ARTWORK_ARCHIVE=/path/to/archive make demo-catalog ARGS="--dry-run"   # says what would happen, writes nothing
ARTWORK_ARCHIVE=/path/to/archive make demo-catalog                    # about 36 pieces, spread across collections and shapes
ARTWORK_ARCHIVE=/path/to/archive make demo-catalog ARGS="--limit=60"  # more; or --all for every piece with a photograph
```

`ARTWORK_ARCHIVE` may also be set in your own shell profile. It is never
written into the repository. To take the pieces away again, or bring them
back, no archive is needed:

```sh
make shell
php artisan demo:catalog --remove    # moves them to the trash; nothing is deleted
php artisan demo:catalog --restore   # brings them back from the trash
```

| Option        | Does                                                                |
| ------------- | ------------------------------------------------------------------- |
| `--dry-run`   | Reads the ledgers and checks the files; writes nothing              |
| `--limit=N`   | How many pieces (36 unless given)                                   |
| `--all`       | Every piece that has a photograph, group photographs included       |
| `--photos=N`  | The most photographs taken for one piece (4 unless given)           |
| `--remove`    | Moves the pieces this command made to the trash, and nothing else   |
| `--restore`   | Brings those pieces back from the trash                             |
| `--archive=…` | Where the archive is inside the container; `make` sets it for you   |
| `-v`          | Also lists identifiers, and the tags and categories with no mapping |

What to know:

- **It runs only where `APP_ENV` is `local`.** It is not part of
  `make seed` and refuses on staging and production.
- **`--all` takes a few minutes and under a gigabyte.** On the owner's
  machine on 7 December 2026 it added 106 pieces and 189 photographs to
  the 36 and 78 already there in four and a half minutes, and the stored
  sources and sizes grew by about 0.9 GB, all under `storage/`, which git
  ignores. Every size is made during the command, not by the queue, so
  the site is complete when it ends. A second `--all` took two seconds
  and changed no row.
- **Photographs take the same road as an upload.** Each file is checked
  against the upload limits and against the checksum in the archive's
  ledger, stored as a source, converted, and made public when its piece
  is. A file that fails a check is skipped and counted, not fatal.
  Archived duplicates, superseded shots, layered editing files and
  supporting assets are never taken.
- **Running it again is safe.** Each piece keeps the archive's permanent
  identifier (`archive-demo:ART-…`, and `archive-demo:ART-…/IMG-…` on
  each photograph). A repeat run adds what is missing and leaves every
  existing piece exactly as it is, including anything changed in the
  studio. A piece in the trash stays there.
- **From the archive's ledger:** the identifier, the title (most are
  proposals not yet confirmed by the artist), the category, and support
  or medium where the ledger states one without a doubt attached.
- **Inferred for demonstration, not confirmed:** the collection (from the
  category) and the subjects (from a short table of tags), both the
  steward's mapping; photograph labels, from the ledger's name for the
  view, and descriptions, from the title alone (a label stays in the
  studio, `D-241`; pieces imported before 11 December 2026 still have
  the view's name in brackets in their descriptions, for Atelier
  Catalog's content preparation to revise, `D-279`); that the piece is on the
  site, not for sale, and that three are featured. Each piece's private
  note lists which is which. No date, size, price or description of the
  work is invented.
- **Nothing is committed.** The pieces live in your local database and the
  files under `storage/`, which git ignores. The tests use a made-up
  archive painted in code. The reading of the ledgers and the mapping
  tables are in `app/Catalog/Archive`, kept apart from this command. It
  is a local demonstration only: the catalog reaches staging and
  production as a reviewed Atelier Catalog export bundle, applied through
  a receiving mechanism on the website that is not yet designed
  (`D-277`), and a general archive importer on the website is deferred.

### An Atelier Catalog package

The real catalog comes from the owner's catalog tool as a package: a
folder with `catalog.json` and `photos/`
([plans/atelier-catalog-sync.md](plans/atelier-catalog-sync.md)). It holds
unpublished work and real photographs, so it stays outside the project and
is never committed. One short-lived container gets it read-only for one
command:

```sh
PACKAGE=/path/to/package make atelier-import ARGS="--dry-run"   # checks everything, writes nothing
PACKAGE=/path/to/package make atelier-import                    # makes the pieces as drafts, with their photos
make atelier-publish ARGS="--site=development"                  # publishes the drafts that are complete
```

The collections and subjects a package names must be on the site first
(Site settings). Bringing the same package in again changes nothing and
finishes a run that stopped. What happened to each piece is kept in
`storage/app/private/atelier/packages/<id>/result.json`. The tests use
the made-up example packages in `tests/Fixtures/atelier-examples`, which
are shared with the catalog tool and must not be edited here.

### Payments while the shop is being built

Phase 5 is in progress. Everything runs on the fake gateway. A Stripe
gateway is written and is **unverified against Stripe**
([stripe.md](stripe.md)); no key for it exists. What runs today, in the
dev stack:

- **The shop is off** until an administrator turns it on under Site
  settings, "Shop". While it is off the public site shows no prices, has
  no cart, and `/cart`, `/checkout` and `/order/…` are "not found". To
  try buying locally: turn it on there, set a shipping rate, and make a
  piece Available, "For sale at a set price", with a price. Outside
  production the shop can be turned on without the three policy pages;
  in production it cannot, and it cannot be turned on anywhere that no
  payment can be taken.
- **The cart** is kept in the visitor's session: which pieces and print
  sizes, and how many. No price is ever stored in it or taken from the
  browser; every view of `/cart` and every press of "Check out" reads the
  prices again (`App\Shop\Cart`).
- **The test payment page**, `/fake-gateway/pay/{reference}`, stands where
  the payment provider's page will. It is headed "TEST PAYMENT PAGE — no
  money moves", is filled in with a made-up buyer, and has buttons for
  what goes wrong (pay and lose the message, pay a wrong amount, pay in
  the last moment, let the page run out, leave). Its routes are not
  registered in production. Use made-up details only.
- **How often checkout may be started** is limited per visitor and per
  network address (`SHOP_STARTS_PER_VISITOR_PER_HOUR`, 12, and
  `SHOP_STARTS_PER_ADDRESS_PER_HOUR`, 40; `config/shop.php`).
- **Holding without paying** is limited per visitor and per network
  address (`D-205`): `SHOP_MAX_UNPAID_PER_ADDRESS` (6),
  `SHOP_HOLD_EXEMPTION_LOOKBACK_MINUTES` (60), and
  `SHOP_HOLDS_BY_ADDRESS` (`false` turns counting by address off, as the
  browser-test instance does). Returning to a payment page is limited by
  `SHOP_ORDER_PAYS_PER_MINUTE` (12). A payment page lasts 35 minutes by
  default.
- **Emails about orders** have their own ceiling,
  `SHOP_ORDER_EMAILS_PER_DAY` (40). The studio is told of every paid
  order whatever the count. To run the orders browser tests alone:
  `make e2e ARGS="--project=shop-desktop --no-deps tests/Browser/shop-orders.spec.ts"`.
- **Requests and quotes.** A series whose pieces Cornelia agrees first
  has a request form at `/made-to-order/{series}/request` while the shop
  is on. `/commissions` and its form exist while "Take commission
  requests" is on under Site settings, "Shop" (off until she turns it
  on; it does not need the shop). Requests are under Requests in the
  studio, for owners and administrators. To try one locally: send a
  request, write a quote there and press "Send to the buyer" (the shop
  must be on); the invitation is in Mailpit (`:8025`), and its link opens
  `/quote/{token}`, which pays through the test payment page. How many
  requests are taken is the Contact form's limit, shared with it. The
  email telling a requester that her request arrived has its own
  ceiling, `SHOP_REQUEST_ACKNOWLEDGEMENTS_PER_DAY` (20), and a quote is
  good for `SHOP_QUOTE_VALID_DAYS` (14) unless she chooses another date
  (`config/shop.php`). "Pay for this" is limited to
  `SHOP_QUOTE_PAYS_PER_MINUTE` (12) per network address and per quote,
  and sending or withdrawing quotes to `SHOP_QUOTE_SENDS_PER_MINUTE` (20)
  per person; the browser-test instance raises both, since every test
  there is one address and one administrator. To run the browser tests
  alone:
  `make e2e ARGS="--project=shop-desktop --no-deps tests/Browser/shop-requests.spec.ts"`.

- **The fake gateway** takes payment wherever no Stripe key is set
  (`config/shop.php`). It takes no money, needs no keys and cannot be
  used in production. Tests tell it to misbehave through
  `App\Payments\Fake\FakeGatewayControl`.
- **Messages from the gateway** are posted to
  `/payments/fake/messages` (and `/payments/stripe/messages`, which
  answers "not found" until Stripe's keys and signing secret are set): no
  session, no form token, known only by their signature. The fake gateway's address is not registered in
  production. Only messages whose signature fails are counted and
  limited; a true one never is.
- **Stripe.** `app/Payments/Stripe` implements the same interface on
  Stripe's hosted Checkout, written from its documentation of 8 December
  2026 and never run against Stripe. It is used only when `STRIPE_SECRET`
  is set, and then only with test keys outside production, a stated
  `STRIPE_MODE` in production, and `STRIPE_WEBHOOK_SECRET`. Its tests
  (`tests/Feature/Shop/Stripe*Test.php`,
  `PaymentGatewayContractTest.php`) use a stand-in for Stripe's API
  behind Laravel's faked HTTP client (`tests/Support/Shop/FakeStripe.php`)
  and call nothing. Never put a key, or anything shaped like one, in the
  repository: placeholders look like `sk_test_PLACEHOLDER`. Settings,
  rules, sources and the test-mode checklist are in
  [stripe.md](stripe.md).
- **`php artisan shop:check-gateway`** says which gateway is in use and,
  with Stripe's keys set, whether Stripe can be reached, in which mode,
  with which API version, and how far the clocks differ. It only reads,
  and prints no secret.
- **`php artisan site:check-mail`** says whether the site's email is fit
  for the live site (`App\Support\MailReadiness`): a real sender and
  name, a mailer that sends (defined, not `log` or `array` by its
  transport, and for SMTP not this machine or Mailpit), and a reply
  destination meant to receive replies. It judges every machine as the live site, so here, with the
  log mailer and the example sender, it fails on purpose. It only reads
  and sends nothing. Buyers' emails ask for a reply only when the site
  has a contact email (their Reply-To); without one they point to the
  Contact page if it is on the site, else ask nothing
  (`App\Notifications\Shop\WritingBack`).
- **`php artisan shop:reconcile`** runs each minute in the `scheduler`
  service. It delivers what is still to be told about orders, applies
  stored messages that were never applied, recovers payment pages that
  were made and never recorded, closes pages whose time has passed, and
  asks again, once a day, about recently paid orders (a refund or a
  dispute whose message never came). The same run settles quotes
  (`App\Shop\Requests\Quotes::sweep()`): it finishes a withdrawal that
  could not close the buyer's payment page when it was asked for, and
  marks as run out the quotes whose last day has passed. It never gives
  up what an order holds because the gateway could not be asked. `--order=1234-5678`
  checks one order. The scheduler discards its output; what it could not
  settle is in the log.
- **What follows a change to an order** (it was paid, not completed,
  refunded, needs attention) is written to `order_announcements` in the
  same transaction and delivered by the queue, or by the next
  reconciliation run if the queue never got it. Listeners must be queued
  and do their work once per announcement number
  (`App\Shop\Announcements`).
- **Locks.** Every change in the shop runs in `App\Shop\ShopTransaction`,
  which states the one order in which rows are locked (order, pieces,
  print sizes, holds, quote) and runs a transaction again when the
  database makes it give way. New code that changes a hold follows it.
- **Tests with real parallel processes**
  (`tests/Feature/Shop/ParallelProcessesTest.php`) run with every
  `make ci` and take under a minute. For a quick local run:
  `php artisan test --exclude-group=parallel`.

### What works and what does not yet

Usable now, locally:

- **Signing in** with a password and a code, a trusted device or a
  passkey; people and invitations; the activity list; My account.
- **Artwork in the studio:** the list, the editor and the guided "Add a
  piece"; photographs (upload, order, labels, captions, descriptions, replace,
  remove and restore); print sizes; publish, hide, trash and restore.
- **Pages** with rich text and pictures, autosave for drafts and explicit
  Save for published pages; site settings and subjects.
- **The public site:** home, the gallery with collection and subject
  filters, artwork pages with the view selector and zoom, her pages, and
  a themed "not found". It shows only published pieces from the studio.

Requests, quotes and invitations to pay are built (work package 7; see
"Requests and quotes" above). The Stripe gateway is written (work
package 8) and not verified against Stripe: no payment has been taken
through it, in test mode or otherwise ([stripe.md](stripe.md)). Prices show on the public site exactly while the shop is on
(`D-131`); adding a page in code is described in
[adding-pages.md](adding-pages.md).

Not verified on the host: the photo pipeline's limits and anything else
in [hosting-verification.md](hosting-verification.md). Everything above
was built and checked in the dev stack only.
[project-status.md](project-status.md) has the detail.

## Checks

`make test`, `make lint`, `make types` and `make ci` run inside the `app`
container, so the stack must be up. No host PHP or Node is needed.

`make ci` also runs `make release-test`, the release tool's own tests and
static analysis.

## Release archives

`make release ARGS="build"` builds the release archive of `HEAD` (or of
any commit you name) into `releases/`, which git ignores, and
`make release ARGS="inspect releases/….tar.gz"` checks one. The tool
lives in `tools/release/` with its own packages and never boots the
application; [its README](../tools/release/README.md) says what a
release holds and what inspection checks. It builds from the commit as
committed, so commit first. Nothing in it reaches a host yet
([plan](plans/deployment-engineering.md)).

The same tool plans a deployment (`plan`, which needs each new migration
reviewed in `database/migration-reviews.json`), reads a journal after an
interruption (`recover`) and seals and verifies encrypted backup sets.

## The host-matched database

`make hostdb-test` runs the PHP suite against a disposable MariaDB set up
like the host's (12.3.4, a 20-second idle timeout, READ COMMITTED), in
memory on its own port; `make hostdb-test ARGS="--group=host-db"` runs
only the tests written for it, and `make hostdb-down` discards it. It
never touches the dev database. See
[host-matched-database.md](host-matched-database.md).

## A site's deployment target

`SITE_TARGET` (`development`, `staging` or `production`) says which site
this is, apart from `APP_ENV` (`D-284`). Locally it is `development` and
nothing changes. On a host, `php artisan site:check-target` checks the
settings against it, and `php artisan site:mark-target` marks a new
database as that target's, once.

## Troubleshooting

- **`podman compose` cannot reach podman**: start the socket,
  `systemctl --user start podman.socket`.
- **`unauthorized` while building the image**: build with `make image`, not
  `podman compose build`. The compose provider can forward stale Docker
  Desktop credentials.
- **A service keeps exiting**: `make logs`. `app` stops on purpose when
  dependency install or migration fails.

## The site's icon

The icon is a set of files in `public/`, named in the head of
`resources/views/app.blade.php` and in `public/site.webmanifest`:

| File                                                       | For                                                        |
| ---------------------------------------------------------- | ---------------------------------------------------------- |
| `favicon.ico` (16, 32 and 48 pixels)                       | Browsers that ask for it by name, and older ones           |
| `favicon-16x16.png`, `favicon-32x32.png`                   | Browser tabs and bookmarks                                 |
| `apple-touch-icon.png` (180 pixels)                        | A shortcut on an iPhone's or iPad's home screen            |
| `android-chrome-192x192.png`, `android-chrome-512x512.png` | A shortcut on an Android home screen, through the manifest |

To change the icon, replace the files under the same names and sizes.
Two things to keep:

- `apple-touch-icon.png` must have no transparency: iOS paints
  transparent parts black. The one here is the owner's round picture laid
  on white, whole.
- The manifest marks its icons `"purpose": "any"`, not `maskable`: a
  maskable icon is cut to a shape by the phone, and the picture reaches
  the edge of its circle.

The manifest's `"display": "browser"` means a home-screen shortcut opens
the site in the browser, not as an app of its own. Each file name is in
`App\Support\ReservedPaths`, so no page of hers can take its address.
Browsers keep an icon for a long time; a changed one may need the
browser's stored copy cleared to show.
