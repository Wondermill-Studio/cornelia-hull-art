# Project brief: Cornelia Hull Art

Written 4 December 2026 as a hand-over for whoever stewards the project
next. It is self-contained: goals, design, decisions, working rules, current
state and what to do next. Where this brief and the code disagree, trust the
code and fix the brief.

## 1. What this is

A custom website for painter **Cornelia Hull** to show and sell her art. She
is best known for small painted stones (farm animals, forest creatures,
landscapes). About 142 works are catalogued across three collections:
Stones (106), Painted objects (10), Paintings and drawings (26).

Two people matter:

- **Cornelia** is the day-to-day user of the admin area. She is older and
  not technical. Everything she touches must be simple, forgiving and in
  plain language.
- **Her son** owns the project, the repository and all decisions. He
  reviews work and approves phase gates. "The owner" below means him.

The site replaces an earlier plan to use WordPress.

### Goals, in priority order

1. Cornelia can add and manage art listings herself, both through a plain
   edit form and a guided step-by-step wizard. The two share the same field
   components.
2. A calm, modern admin area ("the studio") for her bio page and other
   limited content, orders and inquiries.
3. An elegant, coherent public gallery that is easy to navigate, phone
   first, in one of three switchable visual themes.
4. Selling: originals, optional prints, and made-to-order pieces built from
   "themes" with option groups. Payment through Stripe.
5. Good security without burdening an older user: TOTP two-factor with
   long-lived trusted devices.
6. Modern tooling and governance: containers, CI, managed secrets.

### Out of scope for launch (planned for later, in this order)

1. **3D viewers.** A drag-to-rotate turntable built from a zip of carousel
   photos, and a GLB model viewer. The owner moved this to after launch.
2. Auctions on originals.
3. PayPal as a second payment gateway.
4. Automated photogrammetry (an off-host worker that turns a zip into a GLB).
5. Calculated and international shipping.
6. More themes; the studio following the public theme.

## 2. Working agreements

These come from the owner's explicit instructions. Treat them as rules.

1. **Plan before building.** Large new efforts get a written plan and the
   owner's approval first. The current plan is approved; work may proceed
   phase by phase.
2. **Stay inside the project directory.** Do not change, install or
   configure anything on the host machine without telling the owner first
   and getting agreement. Host requirements are listed in
   `docs/development.md`; anything new must be added there and raised with
   him before installation.
3. **Pull requests are deliberate.** Work on one branch per phase with
   regular commits. Open one PR when a cohesive, substantial piece of work
   is ready for review, normally a whole phase. Small fixes ride along on
   the branch in progress. Do not open a PR per change, and do not add
   tools that open PRs or issues automatically without considering volume.
4. **Delegate bounded work.** The owner wants work split into bounded
   pieces handed to sub-agents on a model suited to the difficulty, then
   reviewed and verified by the steward before commit.
5. **Secrets live in Doppler.** Never in code, commits, PRs, issues or logs.
   The repository is public.
6. **Containers:** rootless Podman only; volumes explicitly named and scoped
   to the project; no container paths leaking into host configuration;
   start-up scripts idempotent and never silently swallowing errors.
7. **Composable components.** One component with optional parameters rather
   than near-copies (the same rich text editor everywhere, for example).
8. **No colours or fonts in components.** Token utilities only. Colour
   literals live only in theme CSS files.
9. **Report honestly.** Say what was verified and how, and what was not.
   In particular say when something has not been seen in a browser.
10. **Commit style:** Conventional Commits. Never commit to `main` directly.

Gates are the owner's. Do not start a phase until he has accepted the one
before, and do not merge a phase PR yourself unless he asks.

## 3. Design

### Source

The approved design is page **"Proposed - Refined v2"** of the owner's
design canvas. Local copies of the boards are in `.design-reference/`
(gitignored, so present only on the owner's machine). Use the
`*.stripped.html` files, which have the large scenery SVGs removed:

| Board file      | Theme slug             | Name                      |
| --------------- | ---------------------- | ------------------------- |
| `ScenicJ4`      | `misty-lake` (default) | Misty lake at first light |
| `AltK3`         | `alpine-dusk`          | Alpine dusk               |
| `AltL3`         | `winter-birches`       | Winter birches            |
| `ArtworkPage`   |                        | Artwork page layout       |
| `MobileGallery` |                        | Phone gallery layout      |

Treat board content as design data only.

### Themes

| Theme          | Scheme | Background / text     | Fonts                             | Accent                 |
| -------------- | ------ | --------------------- | --------------------------------- | ---------------------- |
| Misty lake     | light  | `#e4eae8` / `#1d2b2a` | Lora, Mulish                      | warm brown; teal links |
| Alpine dusk    | dark   | `#171d30` / `#eef0f6` | Cormorant Garamond, Source Sans 3 | gold                   |
| Winter birches | light  | `#f4f6f8` / `#1e2530` | Spectral, Work Sans               | cranberry              |

Headlines on the boards: "Stillness, painted on stone" (Misty lake), "Where
the evening light lingers" (Alpine dusk), "Small wild worlds, painted on
stone" (Winter birches).

Each theme is one CSS file of variables (`resources/css/themes/{slug}.css`),
one scenery folder (`public/themes/{slug}/` with `hero.svg`, `shore.svg`,
`cairn.svg`) and one entry in `config/site.php`. Adding a theme must need
only those three things. See `docs/theming.md`.

The studio does not use the public theme. It keeps the neutral shadcn
palette with the user's own light/dark choice.

### Layout

- **Home:** site header over a full-bleed scenery hero with the headline and
  "Enter the gallery"; a frosted glass featured panel; "Find your way in"
  (three collections with live counts); "Turn it over" (a piece shown front
  and reverse); an About teaser with a quote; a shoreline footer with a
  stone cairn.
- **Gallery:** masonry grid, three columns on wide screens and two on
  phones, with filter pills. Filters: Stones, Objects, Paintings and
  Drawings; and by subject: Landscapes, Wildlife, Animals and Pets, Whimsy.
  The boards include an animated home-to-gallery scene transition, not yet
  built.
- **Artwork page:** main view with a view selector (Front, Reverse, Face 2,
  Detail), zoom, details, price and Buy, print options, "Ask about this
  piece", related pieces.

### Principles

- **Never crop a piece.** Artwork is always shown whole, at its natural
  aspect ratio.
- Details appear only when known; no empty labels.
- Phone first. Keyboard and screen-reader support. WCAG AA contrast.

## 4. Architecture and stack

One Laravel application serves both the public site and the studio. Pages
are React components rendered through Inertia, so there is no separate API.
Card details only ever touch Stripe. Nothing on the production host runs
continuously.

| Layer           | Choice                                                                      |
| --------------- | --------------------------------------------------------------------------- |
| Backend         | PHP 8.4, Laravel 13                                                         |
| Database        | MariaDB everywhere: dev, tests, CI and production. No SQLite.               |
| Frontend        | React 19 + TypeScript through Inertia 3, with SSR in dev                    |
| Styling         | Tailwind v4; design tokens as CSS variables with shadcn names               |
| Components      | shadcn/ui (Radix) plus our own built to the same conventions                |
| Build           | Vite (Vite Plus, `vp`), hot reload                                          |
| Typed routes    | Laravel Wayfinder (generated, gitignored)                                   |
| Sign-in         | Laravel Fortify: password, TOTP, recovery codes, passkeys                   |
| Permissions     | spatie/laravel-permission (installed, not yet wired)                        |
| Images          | spatie/laravel-medialibrary + image optimizer (installed, not yet wired)    |
| Rich text       | Tiptap v3 editor; symfony/html-sanitizer on save                            |
| Payments        | stripe/stripe-php behind our own `PaymentGateway` interface (not yet built) |
| Quality         | Pint, Larastan level 7, PHPUnit, `vp check` (oxlint/oxfmt), `tsc`           |
| Dev environment | Rootless Podman Compose                                                     |
| Secrets         | Doppler, project `cornelia-hull-art`, configs `dev` / `stg` / `prd`         |
| Hosting         | Hostinger shared ("unlimited web hosting") plan                             |

### Hosting constraints that shape the design

| Constraint                     | Consequence                                                                 |
| ------------------------------ | --------------------------------------------------------------------------- |
| No long-running processes      | Cron runs Laravel's scheduler each minute, which drains the queue and exits |
| No Node on the server          | Assets are built in CI and uploaded compiled                                |
| No GPU or photogrammetry tools | 3D meshes are built off-host; only a photo turntable can be built on-host   |
| Fixed web root                 | Deploy points the document root at `public/`, with a fallback to document   |

Still to verify on the owner's actual plan: SSH access, cron frequency,
PHP 8.4 with `imagick`, upload size limit, and the **MariaDB version** (dev
and CI use `mariadb:11` until he confirms; pin both to match).

## 5. Decisions made

| #   | Topic                 | Decision                                                                                                                                         |
| --- | --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| 1   | Framework             | Laravel 13 on PHP 8.4                                                                                                                            |
| 2   | React to PHP          | Inertia 3, one app, no REST API                                                                                                                  |
| 3   | Payments              | Our own small `PaymentGateway` interface with a Stripe Checkout driver and a fake gateway for dev and tests. Not Omnipay. PayPal slots in later. |
| 4   | 3D                    | After launch. Turntable from zip on-host; GLB built off-host.                                                                                    |
| 5   | Design                | Canvas page "Proposed - Refined v2", three themes                                                                                                |
| 6   | Who signs in          | Staff only. Shoppers check out as guests. Public registration is to be switched off.                                                             |
| 7   | 2FA comfort           | "Trust this device for 90 days" after a code, plus passkeys                                                                                      |
| 8   | Studio look           | Neutral light/dark, not the public theme                                                                                                         |
| 9   | Repository            | `Wondermill-Studio/cornelia-hull-art` on GitHub. Public. SHA-256 object format.                                                                  |
| 10  | Made-to-order payment | Pay in full at checkout                                                                                                                          |
| 11  | Shipping              | One flat rate set in site settings, US only at launch                                                                                            |
| 12  | Tests                 | Run on MariaDB in a separate `cornelia_test` database                                                                                            |
| 13  | Local address         | `http://corneliahull.localhost:8000`                                                                                                             |

Decisions 3, 6, 7, 10 and 11 were recommendations the owner accepted by
approving the plan without changing them. Re-confirm 10 and 11 with him
before building the shop.

## 6. Scope: what gets built

### Public site

- Home, gallery, artwork page as described under Design.
- Made to order: a list of themes; each theme page builds a custom order
  from option groups (Subject, Style, Size) with a running price.
- About, Contact and other pages rendered from the CMS. Contact and inquiry
  forms with spam protection.
- Cart drawer, Stripe-hosted payment, order confirmation page and email.
- Per-page titles, descriptions and share images; sitemap.

### Studio

- Dashboard: new orders, unanswered inquiries, drafts, shortcuts to the
  three most common tasks.
- Artwork: searchable list; one edit form; a guided wizard (photos, what it
  is, details, selling, review) reusing the form's field components.
- Photos: drag-and-drop upload, reorder, label each view, alt text.
- Prints: per-artwork sizes with price and optional stock.
- Made-to-order themes: description, photos, base price, option groups with
  price adjustments.
- Pages: About, Contact and new pages, with the shared rich text editor.
- Orders and inquiries: status, notes, mark fulfilled, mark handled.
- Site settings: theme picker with previews, headline and home text,
  contact email, flat shipping rate, shop on/off.
- People and roles: invite, assign a role, disable, reset 2FA. Roles are
  bundles of named permissions (owner, admin, editor). Initially any admin
  has every feature; the structure exists so it can be tightened later.

### Shop

- Three things can be sold: an original (one of a kind, marked sold when
  paid), a print, a made-to-order piece (chosen options saved on the order).
- Prices are re-read from the database at checkout. The browser never sets
  a price.
- The Stripe webhook is the only thing that marks an order paid.
- A short hold on an original during checkout prevents selling it twice; an
  abandoned or failed payment releases it.

### Security

- TOTP and passkeys with recovery codes.
- Trusted devices: listed and revocable in settings; all revoked on password
  change or 2FA reset.
- "Keep me signed in" for 30 days on a trusted device; password re-entry
  before sensitive changes.
- Rate limits, security headers and CSP, sanitized rich text, validated
  uploads, signed webhooks, an activity log of studio changes.

### Images

Every upload produces three sizes as WebP: thumbnail (480px), gallery
(1200px) and full (2400px), fitted within those bounds and never cropped,
then optimized.

### Data model

Money is stored as whole cents.

| Table                         | Holds                                                                                                                                                                                                   |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `artworks`                    | A listing: title, slug, kind, summary, description, status (draft / published / archived), availability (not for sale / available / on hold / sold), year, medium, support, dimensions, price, featured |
| `categories`                  | Collections: Stones, Painted objects, Paintings                                                                                                                                                         |
| `subjects`, `artwork_subject` | Filter tags                                                                                                                                                                                             |
| `print_options`               | Print sizes: label, price, optional stock, active                                                                                                                                                       |
| `commission_themes`           | Made-to-order listings: title, description, base price, lead time, status                                                                                                                               |
| `commission_options`          | Choices in a theme: group, label, price adjustment                                                                                                                                                      |
| `pages`                       | CMS pages: title, slug, intro, body, description, status, system flag                                                                                                                                   |
| `settings`                    | Site-wide key and JSON value                                                                                                                                                                            |
| `orders`                      | Number, email, name, status, totals, shipping address, gateway, gateway reference, paid and fulfilled times                                                                                             |
| `order_items`                 | Type (original / print / made to order), linked listing, description, chosen options, quantity, unit price                                                                                              |
| `inquiries`                   | Name, email, message, artwork, handled time                                                                                                                                                             |
| `trusted_devices`             | User, hashed token, label, last used, expiry                                                                                                                                                            |
| `activity_log`                | User, action, subject, time                                                                                                                                                                             |
| `artwork_holds`               | Artwork, order, expiry                                                                                                                                                                                  |
| `media` (library)             | Every photo: owner, collection, label, alt text, generated sizes                                                                                                                                        |
| `spins`                       | 3D viewers. **After launch; do not create yet.**                                                                                                                                                        |

## 7. Phases

| Phase                 | Delivers                                                                                                                             | Done when                                                                                                                 | Status                                    |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------- |
| 1. Foundation         | Repo, CI, Podman stack, Doppler, docs                                                                                                | CI green on `main`                                                                                                        | **Done, merged**                          |
| 2. Design system      | Tokens, three themes, fonts, public layout, shared components, styleguide                                                            | Owner approves the themes                                                                                                 | **Built; awaiting owner's visual review** |
| 3. Studio and catalog | Data model, roles, artwork form and wizard, photo pipeline, prints, pages, settings, people, trusted devices, activity log           | Cornelia adds a piece with photos through the wizard and edits her bio unaided; an editor cannot reach settings or people | Not started                               |
| 4. Public site        | Home, gallery with filters and transition, artwork page, About, Contact, inquiries, SEO, sitemap                                     | Matches the boards in all three themes on phone and desktop; accessibility pass; smooth with 142 pieces                   | Not started                               |
| 5. Shop               | Cart, Stripe Checkout, webhook, orders, emails, made-to-order builder, flat shipping, holds                                          | Test purchases of an original, a print and a made-to-order piece pass; a failed payment releases the original             | Not started                               |
| 6. Launch             | Performance budget, image and scenery optimization, security review, backups, Hostinger deploy, cron, real content, live Stripe keys | Lighthouse 90+ on phone; restore from backup rehearsed; live on the domain                                                | Not started                               |
| After launch          | 3D viewers, then the rest of the "later" list                                                                                        |                                                                                                                           | Not started                               |

The studio comes before the public site so that real listings and photos
exist to build the gallery against. Tests are written inside each phase.
No dates have been set.

## 8. Current state (4 December 2026)

### Repository

- GitHub: `Wondermill-Studio/cornelia-hull-art`, public, default branch
  `main`. No open pull requests. `main` is green.
- `main` contains Phase 1, the MariaDB change and a round of dependency
  upgrades (TypeScript 7, PHPUnit 13, lucide-react 1.x among them).
- **Working branch: `phase-2-design-system`**, pushed. It is ahead of `main`
  and has not been proposed as a PR yet.
- `wip/domain-drafts` exists **only in the owner's local checkout**. It
  holds unreviewed, never-run drafts for Phase 3: enums, models, migrations,
  `SiteSettings`, and a Hostinger deploy workflow. Use it as raw material,
  not as finished work. It includes `Spin` 3D drafts that should be left
  out until after launch.
- Branch protection on `main` is described in `CONTRIBUTING.md` but has
  **not** been configured on GitHub.
- The local checkout was converted from SHA-1 to SHA-256 to match the
  remote. The old history sits in `.git-sha1-backup/` (untracked, excluded);
  the owner may delete it. A stray private repo,
  `tennysonhull/cornelia-hull-art`, was created by mistake and is his to
  delete.

### What exists on `phase-2-design-system`

- **Dev stack** (`compose.yaml`, `containers/app/`, `Makefile`): app, Vite,
  queue, scheduler, MariaDB, Mailpit. All services share the `db`
  container's network namespace, so they talk over `127.0.0.1` and need no
  container DNS package. Ports bind to loopback only. Database volume
  `cornelia-hull-art-db-data`.
- **CI** (`.github/workflows/ci.yml`): lint and static analysis, tests on a
  MariaDB service, production build. Actions pinned by commit.
- **Dependabot:** monthly, one grouped PR per ecosystem, no automatic major
  upgrades. This config is on the phase 2 branch; `main` still has the old
  weekly config until the branch merges.
- **Theme system:** `app/Support/Theme.php`, `Themes.php`, the `themed`
  route middleware, three theme CSS files, per-theme fonts, `ThemedLayout`
  and `ThemeScope`. `?theme=slug` previews a theme outside production.
- **Public components** (`resources/js/components/site/`, documented in
  `docs/components.md`): `SiteLayout`, `SiteHeader`, `SiteFooter`,
  `SceneryHero`, `Panel` (glass or solid), `SectionHeading`, `Eyebrow`,
  `FilterPills`, `ArtworkImage`, `ArtworkCard`, `StatusBadge`,
  `MasonryGrid`, `CategoryCard`, `TurnItOver`, `QuoteBlock`, `SiteLink`,
  `MoreLink`.
- **Rich text** (`resources/js/components/rich-text/`, `docs/rich-text.md`):
  `RichTextEditor` with `default` and `minimal` presets, `RichTextContent`,
  and `App\Support\RichText::clean()` for server-side sanitizing.
- **Styleguide:** `/styleguide` and `/styleguide/home`, non-production only.
- **Starter-kit pages** still in place: `/` is the kit's welcome page;
  `/dashboard`, settings and auth pages are the kit's. Public registration
  is still enabled and must be turned off in Phase 3.
- 104 tests pass. `make ci` passes.

### Known gaps and cautions

- **Nothing in Phase 2 has been verified in a browser by the steward.** The
  pages return 200, build and pass tests. One runtime crash was found by
  the owner (rich text toolbar) and fixed. Expect more visual and
  interaction issues. There is no headless browser in the dev image; adding
  one was proposed and is awaiting the owner's answer.
- The home-to-gallery scene transition is not built (planned for Phase 4).
- Category "pebble" shapes are a flat tint, not the boards' gradients.
- The scenery SVGs are 0.5–0.9 MB each. Phase 6 converts them to
  responsive AVIF/WebP.
- The rich text editor bundle is about 570 kB (184 kB gzipped). Lazy-load it.
- `maxLength` on the editor is enforced in the browser only; validate on
  the server too.
- Design values changed for contrast: the Misty lake eyebrow colour was
  darkened to `#865f34`; Alpine dusk headings use weight 500.

## 9. How to work in this repository

### Environment

- Host: WSL2 (Debian) on Windows. Rootless Podman 5 with the
  `docker-compose` provider, Doppler CLI, `make`, `gh`.
- **Run everything inside the dev stack.** Host PHP and Node on this
  machine are unsuitable (the PHP is a static build; a Windows `npm` can
  shadow the right one).

```sh
make doctor     # check host tools; changes nothing
make up         # start the stack
make ci         # build, Pint, vp check, PHPStan, tsc, tests: what CI runs
make test       # tests only (creates cornelia_test if missing)
make fix        # auto-format
make down       # stop; the database volume is kept
```

One-off commands: `doppler run -- podman compose exec -T app <command>`.

- After a WSL restart: `systemctl --user start podman.socket`, then
  `make up`.
- Build the image with `make image`, never `podman compose build`.
- Site: `http://corneliahull.localhost:8000`. Mail:
  `http://corneliahull.localhost:8025`. Both work from WSL and Windows.
- The dev server runs with `--no-reload` so Doppler values win over `.env`.
  Restart the `app` service after changing PHP configuration or env.
- Tests force the `cornelia_test` database and refuse any database not
  ending in `_test`. Do not weaken this.
- The Doppler CLI on this machine is logged into a workplace the owner has
  not yet confirmed is the right home for this project.

### Conventions

- PHP: Pint formatting, Larastan level 7, form requests for validation,
  `env()` only inside `config/*.php`.
- React: pages in `resources/js/pages/` (public ones under `site/`),
  shadcn components in `components/ui/`, token utilities only.
- New behaviour comes with tests. Migrations must be safe on production
  data.
- Update `docs/` whenever setup, hosting, secrets or components change.

### Documentation map

`README.md`, `CONTRIBUTING.md`, `SECURITY.md`, and in `docs/`:
`development.md`, `secrets.md`, `architecture.md`, `theming.md`,
`components.md`, `rich-text.md`, and this brief.

## 10. What to do next

1. **Close Phase 2.** Get the owner's visual review of `/styleguide` and
   `/styleguide/home` in all three themes, at desktop and phone widths. Fix
   what he finds on the same branch. Then open one PR for the phase.
2. **Resolve the open questions** below as they become blocking.
3. **Start Phase 3** on a new branch once Phase 2 is merged. A sensible
   split into bounded pieces:
    - Data model: migrations, models, enums, factories and seeders (categories
      and subjects seeded; sample artworks for dev). Start from
      `wip/domain-drafts`, without the 3D parts.
    - Roles and permissions; turn off public registration; an owner seeder.
    - Settings store and the site settings screen; switch the active theme
      from configuration to settings (`Themes::active()` is the one method to
      change).
    - Photo pipeline: upload, three sizes, reorder, labels, alt text.
    - Artwork list, edit form and wizard sharing field components.
    - Prints; made-to-order themes and options.
    - Pages with the rich text editor (sanitize on save).
    - People and roles screen.
    - Trusted devices on top of Fortify's two-factor flow. Security
      sensitive: give it the most careful review.
    - Activity log.
    - Studio dashboard and navigation.
    - A plain-language studio guide for Cornelia.

### Open questions for the owner

1. Does Phase 2 look right? (His review is the gate.)
2. May a headless browser (Playwright) be added to the dev image so pages
   can be checked and screenshotted before hand-off?
3. Which MariaDB version does the Hostinger plan run?
4. Is the repository meant to be public? It will hold business logic, and
   artwork photos live in uploads, not in git.
5. Is the Doppler workplace the CLI is logged into the right one?
6. Should branch protection be turned on for `main`?
7. Should the quieter Dependabot config be pushed to `main` now rather than
   waiting for the Phase 2 merge?
8. Is there a target launch date?
9. Where should nightly backups of the database and uploads go?
10. Re-confirm before Phase 5: pay in full for made-to-order, and one flat
    US shipping rate.

## 11. Risks

| Risk                                                                    | Handling                                                                                      |
| ----------------------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| Hostinger upload or memory limits reject large photos                   | Check the limits early; chunked uploads if needed                                             |
| Heavy scenery slows first paint on phones                               | Convert to responsive raster in Phase 6; measure against a budget                             |
| An original is bought twice at once                                     | Hold on checkout start; webhook confirms; expiry releases; covered by tests                   |
| Cornelia is locked out of 2FA                                           | Recovery codes, a passkey as second method, owner-only "reset 2FA"                            |
| The studio is too complicated for her                                   | Wizard first, plain labels, a role without dangerous settings, her test at the end of Phase 3 |
| Very new tooling (Vite Plus, Wayfinder pre-1.0, Tiptap 3, TypeScript 7) | Check installed versions before assuming an API; upgrade majors on purpose                    |
| Visual regressions go unseen                                            | No browser verification exists yet; see open question 2                                       |
