# Decision register

Product and architectural decisions, why they were made, and who approved
them. Add an entry when a decision is made; never rewrite history. To
change a decision, add a new entry and mark the old one superseded.

## How to read it

**Approval** says how firmly a decision is held:

| Value | Meaning |
| --- | --- |
| Explicit | The owner stated or approved it in so many words |
| Provisional | A steward recommendation the owner accepted by approving the plan without changing it. Re-confirm before building on it heavily. |
| Steward | An implementation choice made by the steward within an approved scope and reported to the owner, who has not objected. Not an owner decision. |
| Proposed | Suggested; not yet accepted |

**Status** is Active, Superseded (with the replacing entry) or Open.

Dates are when the decision was made. Everything so far dates from the
project's first working day, 4 December 2026, unless noted. Rationale is
recorded only where it was actually given; a blank means none was stated.

## Product and scope

| ID | Decision | Rationale and alternatives | Approval | Status |
| --- | --- | --- | --- | --- |
| D-001 | Build a custom site rather than use WordPress | Owner's starting point; WordPress was the earlier idea | Explicit | Active |
| D-005 | The design source is canvas page "Proposed - Refined v2": Misty lake, Alpine dusk, Winter birches | Owner named the page. The first link he sent pointed at the same page under an earlier name. | Explicit | Active |
| D-006 | Only staff sign in; shoppers check out as guests; public registration off | No customer accounts to secure or support | Provisional | Active; registration is still on in code until Phase 3 |
| D-007 | Two-factor comfort: "trust this device for 90 days" after a code, plus passkeys | The owner required TOTP "with expirations that are friendly for old people" (explicit). The 90-day period and passkeys are the steward's proposal: roughly four codes a year per device, and a stolen password alone still fails. | Requirement explicit; mechanism provisional | Active |
| D-010 | Made-to-order pieces are paid in full at checkout | Simplest for small painted stones. Alternative offered: request first, Cornelia approves, then a payment link. | Provisional | Active; re-confirm before Phase 5 |
| D-011 | One flat shipping rate set in site settings; United States only at launch | Avoids a carrier-rates integration for small items | Provisional | Active; re-confirm before Phase 5 |
| D-014 | 3D viewers are built after the initial launch | Owner's one change to the plan. Supersedes the plan's original phase 6. | Explicit | Active |
| D-015 | When built, 3D is a photo turntable made from the zip on the server, with true meshes built off-host and uploaded as GLB | Shared hosting cannot run photogrammetry; a rotating photo sequence is the real photographs. The owner's original wish was for the backend to stitch a zip into a 3D presentation. | Provisional | Active; revisit when the work is scheduled |
| D-028 | Phase order: studio before public site | Real listings and photos exist to build the gallery against | Provisional | Active |
| D-037 | Roles and permissions are scaffolded, but initially any admin has every feature | Owner's brief | Explicit | Active |
| D-038 | Auctions on originals, PayPal and other gateways are later features | Owner's brief: after the core is stable; low priority | Explicit | Active |

## Architecture and stack

| ID | Decision | Rationale and alternatives | Approval | Status |
| --- | --- | --- | --- | --- |
| D-002 | Laravel 13 on PHP 8.4 | The owner specified a PHP backend because of Hostinger (explicit). Laravel was the steward's choice: runs on shared hosting and ships sign-in, TOTP, queues, mail and migrations. | Backend language explicit; framework provisional | Active |
| D-003 | React talks to PHP through Inertia 3; one app, no REST API | The owner required a modern React frontend with SPA features (explicit). Inertia gives SPA navigation without building and securing an API. | Requirement explicit; Inertia provisional | Active |
| D-004 | Payments go through our own small `PaymentGateway` interface with a Stripe Checkout driver and a fake gateway | Stripe primary is the owner's requirement (explicit). He also preferred building on "a good open-source payment interface project". The steward recommended against Omnipay because its Stripe driver lags modern Checkout, keeping our interface Omnipay-shaped so PayPal can slot in. Hosted Checkout keeps card data off the server. | Provisional; departs from a stated preference | Active; re-confirm before Phase 5 |
| D-008 | The studio uses a neutral light/dark palette, not the public theme | Stays calm and legible whichever public theme is live; tokens are shared so it could follow the theme later | Provisional | Active |
| D-012 | MariaDB everywhere, including tests and CI | Owner: match what Hostinger provides. Supersedes D-012a. | Explicit | Active |
| D-012a | Tests run on in-memory SQLite | Starter-kit default | Steward | Superseded by D-012 |
| D-013 | Hosting is Hostinger's shared "unlimited web hosting" plan | Owner already has the plan | Explicit | Active; capabilities unverified, see project status |
| D-016 | Tailwind v4 with themes defined as CSS variables following shadcn conventions; shadcn components or our own in the same style; no direct colours in components | Owner's brief | Explicit | Active |
| D-017 | Components are composable and reused with optional parameters instead of duplicated variants | Owner's brief; the shared rich text editor is his example | Explicit | Active |
| D-029 | Three image sizes per upload: thumbnail 480px, gallery 1200px, full 2400px, as WebP, fitted and never cropped | Three sizes via a popular library is the owner's requirement (explicit). The pixel sizes and WebP are the steward's choice. | Requirement explicit; sizes steward | Active; not yet implemented |
| D-030 | Theme mechanism: `data-theme` and `data-scheme` on the page, one stylesheet and font set per theme, and a full page load when moving between studio and site or between themes | Avoids a flash of the wrong theme and keeps the studio isolated | Steward | Active |
| D-032 | Rich text is edited with Tiptap and sanitized on save with an allow-list matching what the editor can produce | One editor for pages, listings and themes; stored HTML is safe to render | Provisional | Active |
| D-036 | On Hostinger: queue drained by cron through the scheduler; assets built in CI; deployment by a manually triggered workflow | Follows from shared-hosting constraints, which are themselves assumptions | Provisional | Active |
| D-039 | Source photographs are preserved: derivatives, optimization, replacement and deletion must not destroy the only original | Owner's instruction. The strategy is to be designed in Phases 3 and 6. | Explicit | Active; not yet implemented |

## Repository, tooling and process

| ID | Decision | Rationale and alternatives | Approval | Status |
| --- | --- | --- | --- | --- |
| D-009 | The repository is `Wondermill-Studio/cornelia-hull-art` | The owner created it and corrected the steward. Supersedes D-009a. It is public and uses SHA-256 object hashes; whether public visibility is intended is an open question. | Location explicit; visibility unconfirmed | Active |
| D-009a | A private repository under the owner's personal account | The original brief asked for the repository in his main account; the plan recommended private because it would hold business logic | Provisional | Superseded by D-009 |
| D-018 | Plan first: large efforts get a written plan and approval before implementation | Owner, after the steward began building from the brief | Explicit | Active |
| D-019 | The project is self-contained in its directory; any host-level dependency or change is raised with the owner before it is made | Owner | Explicit | Active |
| D-020 | Pull requests only for cohesive, substantial work; bounded work is delegated to sub-agents on proportionate models and reviewed independently | Owner, after small pull requests accumulated | Explicit | Active |
| D-021 | The local address is `corneliahull.localhost`, reachable from WSL and Windows | Owner. The port stays in the address (`:8000`) because dropping it would need a host-level change; that part is the steward's assumption. | Explicit; port steward | Active |
| D-022 | Dev containers share one network namespace and talk over `127.0.0.1`; ports bind to loopback only | Avoids the `aardvark-dns` host package that Podman needs for container-name DNS | Steward | Active |
| D-023 | Dev containers run as container root, which rootless Podman maps to the host user | The `keep-id` user mapping caused an intermittent start failure. Supersedes the first design, which used `keep-id`. | Steward | Active |
| D-024 | The dev server runs with `--no-reload` | Otherwise values in `.env` override the Doppler values | Steward | Active |
| D-025 | Tests force a separate `cornelia_test` database and refuse any database not ending in `_test` | Tests wipe the database they use | Steward | Active |
| D-026 | Dependabot runs monthly, one grouped pull request per ecosystem, no automatic major upgrades | Follows D-020. Supersedes a weekly, multi-group configuration that opened five pull requests at once. | Steward, following an explicit instruction to be more intentional | Active on the phase 2 branch; `main` has the old configuration until merge |
| D-027 | The local history was converted from SHA-1 to SHA-256 | The remote repository uses SHA-256 and refuses SHA-1 pushes | Steward | Active |
| D-031 | Secrets are managed in Doppler, project `cornelia-hull-art`, configs `dev`, `stg`, `prd` | Owner's brief: the newly adopted Doppler | Explicit | Active; the workplace it lives in is unconfirmed |
| D-033 | Podman, moving away from Docker, with hot reload in a containerized dev environment | Owner's brief | Explicit | Active |
| D-034 | Browser verification uses Playwright in a dedicated container behind an optional Compose profile; artifacts stay out of git | The owner approved Playwright with constraints: container-only, nothing on the host, prefer a dedicated container, simple Makefile commands. The official Playwright image was chosen so the app image does not grow. | Explicit; image choice steward | Active |
| D-035 | Project documentation is organised as a brief, a status document and this register | Owner: the repository is the durable source of project knowledge | Explicit | Active |
| D-040 | An external assistant acts as interim project steward and independent reviewer until the owner moves orchestration to his own system | Owner | Explicit | Active |

## Design implementation

Choices made while implementing the approved boards. All are the steward's
and await the owner's visual review of Phase 2.

| ID | Decision | Rationale and alternatives | Approval | Status |
| --- | --- | --- | --- | --- |
| D-041 | Misty lake eyebrow colour darkened from `#a0723f` to `#865f34` | The board value is 3.47:1 against the background and fails WCAG AA; the new value is 4.66:1 | Steward | Active |
| D-042 | Alpine dusk headings use weight 500 | The board asks for 400 but loads Cormorant Garamond only at 500 and 600, so 500 is what it showed | Steward | Active |
| D-043 | Base corner radius is 0; panels and tiles have their own radius tokens | The boards' buttons are square | Steward | Active |
| D-044 | The shoreline and cairn live in the site footer | The boards place them at the end of the About section; in the footer every page gets them | Steward | Active |
| D-045 | The phone gallery has two columns | Follows the mobile gallery board | Steward | Active |
| D-046 | Input borders, error colours and muted surfaces were chosen by the steward | The boards do not define them | Steward | Active |
| D-047 | The animated home-to-gallery transition is deferred to Phase 4 | It belongs with the real gallery page | Steward | Active |

Further implementation choices from the Phase 2 browser review are listed
in [project-status.md](project-status.md).
