# Project brief: Cornelia Hull Art

The enduring definition of the project: what it is for, who it serves, what
it must do, and how work on it is carried out. It changes rarely.

- Where the project stands right now: [project-status.md](project-status.md)
- Why things are the way they are: [decisions.md](decisions.md)
- Technical detail: the specialised documents listed in the
  [README](../README.md#documentation)

Where this brief and the code disagree, trust the code and fix the brief.
Decision identifiers such as `D-012` refer to the decision register.

## 1. Vision and objectives

A custom website for painter **Cornelia Hull** to show and sell her art. She
is best known for small painted stones: farm animals, forest creatures and
landscapes in a few styles. 142 works are catalogued across three
collections: Stones (106), Painted objects (10), Paintings and drawings
(26). The catalog and its photographs live in the owner's archive, outside
this repository; see [catalog-assessment.md](catalog-assessment.md).

The site replaces an earlier plan to use WordPress.

Objectives, in priority order:

1. Cornelia can add and manage art listings herself.
2. A calm, modern admin area ("the studio") for her bio page, other limited
   content, orders and inquiries.
3. An elegant, coherent public gallery that is easy to navigate, phone
   first, in one of three switchable visual themes.
4. Selling: originals, optional prints, and made-to-order pieces. Payment
   through Stripe.
5. Good security that does not burden an older user.
6. Modern tooling and governance: containers, CI, managed secrets.

**The primary measure of success** is Cornelia's ability to operate the
studio independently.

## 2. People and their needs

### Cornelia, the artist

The day-to-day user of the studio. She is older and not technical.

- Add a piece with photos, and edit it later, without help.
- Edit her bio and a few other pages.
- See new orders and messages and mark them dealt with.
- Sign in securely without being asked for a code constantly.

The studio must favour plain language, forgiving workflows, clear feedback
and progressive disclosure over exposing every feature at once. Anything
she can do must be hard to do wrongly and easy to undo.

### The owner

Her son. He owns the project, the repository and every decision, reviews
work and approves phase gates. "The owner" below means him.

- A site he can maintain and extend: composable components, documented
  conventions, tests, CI.
- Confidence that secrets, payments and his mother's account are safe.
- Deliberate, reviewable increments rather than a stream of small changes.

### Visitors and buyers

- Browse the work comfortably on a phone.
- See each piece whole and from more than one side.
- Buy an original or a print, or order a custom piece, without creating an
  account.
- Ask a question about a piece.

## 3. Requirements and scope

### Public site

- **Home**, **gallery** and **artwork page** as described under
  [Design direction](#4-design-direction).
- **Made to order:** a list of themes; each theme page builds a custom order
  from option groups (Subject, Style, Size) with a running price.
- **About, Contact and other pages** rendered from the CMS. Contact and
  inquiry forms with spam protection.
- **Cart and checkout:** cart drawer, Stripe-hosted payment, order
  confirmation page and email.
- Per-page titles, descriptions and share images; a sitemap.
- Phone-first layouts; keyboard and screen-reader support.

### Studio

- **Dashboard:** new orders, unanswered inquiries, drafts, shortcuts to the
  three most common tasks.
- **Artwork:** a searchable list; one edit form; and a guided wizard
  (photos, what it is, details, selling, review). The form and the wizard
  share the same field components and overlap heavily by design.
- **Listings cover** current pieces and historical ones no longer for sale.
- **Photos:** drag-and-drop upload, reorder, label each view, alt text,
  progress and error states.
- **Prints:** per-artwork sizes with price and optional stock.
- **Made-to-order themes:** description, photos, base price, option groups
  with price adjustments. Built in Phase 5 with the order builder
  (`D-062`).
- **Pages:** About, Contact and new pages, edited with the shared rich text
  editor.
- **Orders and inquiries:** status, notes, mark fulfilled, mark handled.
- **Site settings:** theme picker with previews, headline and home text,
  contact email, flat shipping rate, shop on/off.
- **People and roles:** invite, assign a role, disable, reset 2FA. Roles
  are bundles of named permissions (owner, administrator, editor). The
  owner holds the owner role and Cornelia is an administrator. An
  administrator has every feature except those that touch an owner or
  ownership; an editor has no administrative access (`D-063`).
- **Laptop first.** The studio is designed for Cornelia's laptop and stays
  usable on a tablet and a phone (`D-066`).
- **Saving.** Drafts save themselves. Published content changes only when
  she presses Save, and an edit can be abandoned without touching the
  public listing (`D-067`).
- **Nothing is deleted for good** through the studio (`D-064`).

### Shop

- Three things can be sold: an **original** (one of a kind, marked sold when
  paid), a **print** (size options, optional stock), a **made-to-order
  piece** (chosen options saved on the order).
- Prices are re-read from the database at checkout. The browser never sets
  a price.
- The payment provider's signed webhook is the only thing that marks an
  order paid.
- A short hold on an original during checkout prevents selling it twice; an
  abandoned or failed payment releases it.
- A fake gateway for development and tests, so no Stripe keys are needed to
  work on the site.

**Commerce integrity** needs particular care when the shop is built:
concurrent purchases of the same original, expired holds, delayed or
repeated webhooks, reconciling payments against orders, and stock
consistency for prints. Each must have explicit handling and tests.

### Security

- TOTP two-factor and passkeys, with recovery codes. Two-factor is
  required for every studio account (`D-065`).
- Trusted devices, so a code is needed only occasionally on a known device.
  Listed and revocable in settings; all revoked when the password changes
  or 2FA is reset.
- "Keep me signed in" on a trusted device; password re-entry before
  sensitive changes.
- Staff accounts only. No public registration.
- Login and form rate limits, security headers and CSP, sanitized rich
  text, validated uploads, signed webhooks, an activity log of studio
  changes.

### Images

- Every upload produces three sizes as WebP: thumbnail (480px) for listing
  grids, gallery (1200px) and full (2400px). Each is fitted within its
  bound and **never cropped**, then optimized. Optimization is ongoing: new
  uploads are processed as they arrive.

**Three kinds of photograph** (`D-075`). The photographic masters (RAW,
TIFF, edited versions) stay in the owner's archive outside the website.
The website keeps the source photographs it is given, privately and byte
for byte, and generates web derivatives from them. It is not an asset
manager or a RAW processor. JPEG, PNG and WebP are accepted.

**Media privacy** (`D-076`). Photographs of unpublished pieces, removed
photographs and source files are never reachable from a public address.

**Artwork preservation.** Uploaded source photographs are valuable assets
and may be the only record of a piece that has been sold. Generating
derivatives, optimizing, replacing and deleting must never destroy the only
original photograph of an artwork. A preservation, retention and backup
strategy is to be established in the phases that build the photo pipeline
(Phase 3) and backups (Phase 6): keep the untouched upload, make deletion
recoverable, and include originals in off-host backups.

### Out of scope for launch

Planned for later, in this order:

1. **3D viewers** (`D-014`). A drag-to-rotate turntable built from a zip of
   timed carousel photos, and a GLB model viewer, one or more per listing,
   looking as real as possible.
2. Auctions on originals: bids, reserve, end time, outbid emails. Intended,
   and possibly the main way originals will be sold (`D-178`); the shop
   keeps a piece's sales method apart from its availability for this.
3. PayPal as a second payment gateway.
4. Automated photogrammetry: an off-host worker that turns a zip into a GLB.
5. Calculated and international shipping.
6. More themes; the studio following the public theme.
7. **Receiving from Atelier Catalog** (`D-276`, `D-277`). The owner's
   independent catalog tool, Atelier Catalog, owns archive organisation,
   export preparation, mapping for each destination, synchronisation and
   publication review. Its reviewed export bundles come first, and the
   first of them needs a bounded receiving and application mechanism on
   the website; an authenticated synchronisation API follows. The design
   of both waits for the Atelier integration proposal; nothing is
   designed or built for either yet, and a general-purpose archive
   importer on the website is deferred. The
   website keeps its authority over validation, photograph processing,
   stable identifiers, publication requirements, slugs and the edits made
   in the Studio.

### Data model

Money is stored as whole cents. Tables are created in the phase that needs
them. The Phase 3 tables are specified in the
[Phase 3 plan](plans/phase-3-studio-and-catalog.md#5-data-model), which
was checked against the existing catalog
([catalog-assessment.md](catalog-assessment.md)).

| Table                         | Holds                                                                                                                                                                                                                      |
| ----------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `artworks`                    | A listing: title, slug, summary, description, status (draft / published / archived), availability (not for sale / available / on hold / sold), year, medium, support, dimensions, price, featured, optional curation order |
| `categories`                  | Collections: Stones, Painted objects, Paintings                                                                                                                                                                            |
| `subjects`, `artwork_subject` | Filter tags: Landscapes, Wildlife, Animals and Pets, Whimsy                                                                                                                                                                |
| `print_options`               | Print sizes: label, price, optional stock, active                                                                                                                                                                          |
| `commission_themes`           | Made-to-order listings: title, description, base price, lead time, status                                                                                                                                                  |
| `commission_options`          | Choices in a theme: group, label, price adjustment                                                                                                                                                                         |
| `pages`                       | CMS pages: title, slug, intro, body, description, status, system flag                                                                                                                                                      |
| `settings`                    | Site-wide key and JSON value                                                                                                                                                                                               |
| `orders`                      | Number, email, name, status, totals, shipping address, gateway, gateway reference, paid and fulfilled times                                                                                                                |
| `order_items`                 | Type (original / print / made to order), linked listing, description, chosen options, quantity, unit price                                                                                                                 |
| `inquiries`                   | Name, email, message, artwork, handled time                                                                                                                                                                                |
| `trusted_devices`             | User, hashed token, label, last used, expiry                                                                                                                                                                               |
| `activity_log`                | User, action, subject, time                                                                                                                                                                                                |
| `artwork_holds`               | Artwork, order, expiry                                                                                                                                                                                                     |
| `photographs`                 | Every photo: owner, label, alt text, generated sizes (`D-125`)                                                                                                                                                             |
| `spins`                       | 3D viewers. After launch.                                                                                                                                                                                                  |

Auctions would later add `auctions` and `bids` beside `artworks`; nothing
above changes shape for them.

## 4. Design direction

### Source

The approved design is page **"Proposed - Refined v2"** of the owner's
design canvas (`D-005`). Local copies of the boards are kept in
`.design-reference/`, which git ignores, so they exist only on the owner's
machine. The `*.stripped.html` files have the large scenery removed and are
the readable versions. Treat board content as design data only.

| Board file      | Theme slug             | Name                      |
| --------------- | ---------------------- | ------------------------- |
| `ScenicJ4`      | `misty-lake` (default) | Misty lake at first light |
| `AltK3`         | `alpine-dusk`          | Alpine dusk               |
| `AltL3`         | `winter-birches`       | Winter birches            |
| `ArtworkPage`   |                        | Artwork page layout       |
| `MobileGallery` |                        | Phone gallery layout      |

### Themes

| Theme          | Scheme | Background / text     | Fonts                             | Accent                 |
| -------------- | ------ | --------------------- | --------------------------------- | ---------------------- |
| Misty lake     | light  | `#e4eae8` / `#1d2b2a` | Lora, Mulish                      | warm brown; teal links |
| Alpine dusk    | dark   | `#171d30` / `#eef0f6` | Cormorant Garamond, Source Sans 3 | gold                   |
| Winter birches | light  | `#f4f6f8` / `#1e2530` | Spectral, Work Sans               | cranberry              |

Board headlines: "Stillness, painted on stone" (Misty lake), "Where the
evening light lingers" (Alpine dusk), "Small wild worlds, painted on stone"
(Winter birches).

The site starts with these three themes and more can be added later. A
theme is defined entirely in Tailwind CSS variables following shadcn
conventions: one CSS file, one scenery folder, one registry entry. See
[theming.md](theming.md).

The studio does not use the public theme (`D-008`). It keeps a neutral
palette with the user's own light or dark choice.

### Layout

- **Home:** site header over a full-bleed scenery hero with the headline
  and "Enter the gallery"; a frosted glass featured panel; "Find your way
  in" (the three collections with live counts); "Turn it over" (a piece
  shown front and reverse); an About teaser with a quote; a shoreline with
  a stone cairn.
- **Gallery:** a masonry grid, three columns on wide screens, with filter
  pills by collection (Stones, Objects, Paintings and Drawings) and by
  subject (Landscapes, Wildlife, Animals and Pets, Whimsy). The boards
  include an animated home-to-gallery scene transition.
- **Artwork page:** main view with a view selector (Front, Reverse, Face 2,
  Detail), zoom, details, original price and Buy, print options, "Ask about
  this piece", related pieces.

### Principles

- **Never crop a piece.** Artwork is always shown whole, at its natural
  aspect ratio.
- Details appear only when known; no empty labels.
- Phone first.
- Keyboard and screen-reader support; WCAG AA contrast.
- No colours or fonts in components. Components use design-token utilities;
  colour values live only in theme files.
- One component with optional parameters rather than near-copies. The same
  rich text editor serves pages, listings and themes.

Component reference: [components.md](components.md) and
[rich-text.md](rich-text.md).

## 5. Architectural direction

One Laravel application serves both the public site and the studio. Pages
are React components rendered through Inertia, so there is no separate API.
Card details only ever touch the payment provider. Nothing on the
production host runs continuously. More in
[architecture.md](architecture.md).

| Layer        | Choice                                                           |
| ------------ | ---------------------------------------------------------------- |
| Backend      | PHP 8.4, Laravel 13                                              |
| Database     | MariaDB everywhere: development, tests, CI and production        |
| Frontend     | React 19 + TypeScript through Inertia 3                          |
| Styling      | Tailwind v4; design tokens as CSS variables with shadcn names    |
| Components   | shadcn/ui (Radix) plus our own built to the same conventions     |
| Build        | Vite (Vite Plus) with hot reload                                 |
| Typed routes | Laravel Wayfinder                                                |
| Sign-in      | Laravel Fortify: password, TOTP, recovery codes, passkeys        |
| Permissions  | spatie/laravel-permission                                        |
| Images       | The application's own photograph storage and Imagick (`D-125`)   |
| Rich text    | Tiptap editor; symfony/html-sanitizer on save                    |
| Payments     | stripe/stripe-php behind our own `PaymentGateway` interface      |
| Quality      | Pint, Larastan level 7, PHPUnit, oxlint/oxfmt, `tsc`, Playwright |
| Development  | Rootless Podman Compose; see [development.md](development.md)    |
| Secrets      | Doppler; see [secrets.md](secrets.md)                            |
| Hosting      | Hostinger shared hosting                                         |

### Hosting constraints

Hostinger shared hosting shapes the design:

| Constraint                     | Consequence                                                                                                                   |
| ------------------------------ | ----------------------------------------------------------------------------------------------------------------------------- |
| No long-running processes      | Cron runs Laravel's scheduler each minute, which drains the job queue and exits                                               |
| No Node on the server          | Assets are built in CI and uploaded compiled                                                                                  |
| No GPU or photogrammetry tools | 3D meshes are built off-host; only a photo turntable can be built on-host                                                     |
| Fixed web root                 | Only Laravel's `public/` may be served. How is settled on the account; see [hosting-verification.md](hosting-verification.md) |

Deployment is by a command-line tool in this repository: an artifact
built from an exact commit, installed over SSH into a release of its own,
with migrations reviewed, a consistent backup first and a rollback ready.
The owner drives it at first; a GitHub workflow that deploys is
considered only once owner-driven deployment, the scope of host access
and recovery have been shown (`D-270`,
[deployment-engineering.md](plans/deployment-engineering.md)). Catalog
data is never part of a release. The database and uploaded media are to
be backed up nightly off-host.

**Hosting compatibility.** These constraints are assumptions about the
plan, not verified facts. The actual Hostinger environment must be checked
early enough to avoid architectural surprises: before the photo pipeline is
finalised in Phase 3 at the latest. The list of capabilities, separating what
Hostinger documents from what has been observed on the account, is in
[hosting-verification.md](hosting-verification.md).

**Staging.** A private staging site on the same hosting is introduced in
Phase 3 so that Cornelia can test remotely, and is kept for later phases
(`D-071`). The production launch stays in Phase 6.

## 6. Working agreements

These come from the owner's instructions. Treat them as rules.

1. **Plan before building.** Large new efforts get a written plan and the
   owner's approval first.
2. **Gates are the owner's.** Do not start a phase until he has accepted
   the one before. Do not modify `main`, merge branches or open a phase
   pull request without his approval.
3. **Stay inside the project directory.** Do not change, install or
   configure anything on the host machine without raising it with the owner
   first. Host requirements are listed in
   [development.md](development.md#host-requirements).
4. **Pull requests are deliberate.** One branch per phase with regular
   commits; one pull request when a cohesive, substantial piece of work is
   ready for review. Small fixes ride along on the branch in progress. Do
   not add tools that open pull requests or issues automatically without
   considering the volume.
5. **Delegate bounded work.** Split work into bounded pieces, hand each to
   a sub-agent on a model proportionate to its difficulty, and review the
   result independently before accepting it.
6. **Secrets live in Doppler.** Never in code, commits, pull requests,
   issues, logs, screenshots or test artifacts.
7. **Containers:** rootless Podman; volumes explicitly named and scoped to
   the project; no container paths in host configuration; start-up scripts
   idempotent and never silently suppressing errors.
8. **Verify in a browser.** Interface work is checked in the headless
   browser before hand-off; see [browser-testing.md](browser-testing.md).
9. **Report honestly.** Distinguish what was verified from what is believed
   to work.
10. **Commits** follow Conventional Commits.
11. **The repository is the source of knowledge.** Keep the brief, status
    and decision register current so a new steward needs no conversation
    history. Record a decision when it is made, with who approved it.

Contributor mechanics are in [CONTRIBUTING.md](../CONTRIBUTING.md).

## 7. Phases and acceptance criteria

The studio comes before the public site so that real listings and photos
exist to build the gallery against. Tests are written inside each phase,
not at the end. Each phase ends in one pull request that passes CI. No
dates have been set.

| Phase                 | Delivers                                                                                                                                                                                                                                                                                                                                                                                     | Accepted when                                                                                                                                                                                                                                                             |
| --------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1. Foundation         | Repository, CI, Podman stack with hot reload, Doppler, Makefile, documentation                                                                                                                                                                                                                                                                                                               | The stack serves the app with hot reload; CI is green on `main`; no secret is in the repository                                                                                                                                                                           |
| 2. Design system      | Token set, three theme files, fonts, scenery, public layout, shared components, a component reference page, browser verification                                                                                                                                                                                                                                                             | Switching theme in one place restyles every component; no colour literal in any component; the owner approves the themes                                                                                                                                                  |
| 3. Studio and catalog | Data model, roles and permissions, artwork form and wizard, photo pipeline with source preservation and media privacy, prints, pages with rich text, site settings, people and roles, trusted devices, activity log, isolated browser tests in CI, private staging                                                                                                                           | Cornelia adds a piece with photos through the wizard and edits her bio without help, testing remotely on her own laptop; an editor role cannot reach settings or people. Full criteria in the [plan](plans/phase-3-studio-and-catalog.md#13-test-strategy-and-acceptance) |
| 4. Public site        | Home, gallery with filters and scene transition, artwork page with view selector, About, Contact, inquiries, SEO, sitemap                                                                                                                                                                                                                                                                    | Matches the boards in all three themes on phone and desktop; accessibility pass; the gallery stays smooth with 142 pieces                                                                                                                                                 |
| 5. Shop               | Cart, Stripe Checkout, webhook, orders in the studio, confirmation emails, made-to-order themes and builder, flat shipping, holds on originals                                                                                                                                                                                                                                               | Test-mode purchase of an original, a print and a made-to-order piece; the original shows Sold; a failed or abandoned payment releases it; the commerce-integrity cases are tested                                                                                         |
| Design refinement     | One cohesive review by the owner of how the whole site looks and moves, and the changes it calls for (`D-158`). Between Phase 5 and launch preparation; no new functionality                                                                                                                                                                                                                 | The owner has reviewed the complete site in all three themes on a phone and a laptop, and the changes he asks for are made                                                                                                                                                |
| 6. Launch             | Performance budget, image and scenery optimization, security headers and review, backups including source photographs, production deploy, cron, the existing catalog applied from a reviewed Atelier Catalog export bundle, through the website's receiving mechanism (designed with the Atelier proposal), as an operation apart from the release (`D-277`), real content, live Stripe keys | Lighthouse 90+ on phone for home, gallery and artwork pages; restore from backup rehearsed; live on the real domain                                                                                                                                                       |
| After launch          | 3D viewers, then the rest of the later list                                                                                                                                                                                                                                                                                                                                                  | A real carousel shoot of one stone uploads as a zip and spins smoothly on a phone                                                                                                                                                                                         |

### Requirements set during review

Set by the owner on 5 December 2026 after the independent review of
Phase 2. They bind the phases named; they do not authorise starting them.

| Requirement                                                                                                             | Applies               |
| ----------------------------------------------------------------------------------------------------------------------- | --------------------- |
| Rich text character limits are enforced on the server wherever a limit applies                                          | From Phase 3          |
| Real CMS persistence has regression coverage from browser to server to database and back to the browser                 | Phase 3               |
| The rich text editor's toolbar on a phone is evaluated with the intended studio user                                    | Phase 3               |
| Artwork presentation is tested with representative portrait, landscape, square and irregularly proportioned photographs | Phases 3 and 4        |
| A basic automated browser verification gate runs in CI, proportionate and reliable                                      | By the end of Phase 3 |
| Actual Hostinger capabilities are verified                                                                              | Early in Phase 3      |
| Artwork source photographs are preserved independently of generated derivatives (`D-039`)                               | Phase 3 onward        |

### Standing risks

| Risk                                                                    | Handling                                                                                      |
| ----------------------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| Hostinger upload or memory limits reject large photos                   | Verify limits early; chunked uploads if needed                                                |
| Heavy scenery (0.5–0.9 MB SVG each) slows first paint on phones         | Convert to responsive raster in Phase 6; measure against a budget                             |
| An original is bought twice at once                                     | Hold on checkout start; webhook confirms; expiry releases; tested                             |
| Cornelia is locked out of 2FA                                           | Recovery codes, a passkey as a second method, an owner-only "reset 2FA"                       |
| The studio is too complicated for her                                   | Wizard first, plain labels, a role without dangerous settings, her test at the end of Phase 3 |
| The only photograph of a sold piece is lost                             | Source preservation and backups, as under Images                                              |
| Very new tooling (Vite Plus, Wayfinder pre-1.0, Tiptap 3, TypeScript 7) | Check installed versions before assuming an API; upgrade major versions on purpose            |
