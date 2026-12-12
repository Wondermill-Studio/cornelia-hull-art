# Deployment engineering: implementation plan

**Status:** approved by the owner on 11 December 2026 (`D-281`), with
PHP 8.4, Symfony Console and Process, the host-side helper, the commands,
PHPUnit and local rehearsals as proposed. Host-independent work is under
way on `deployment-engineering`; §10 records what is built and the
checkpoint where the Hostinger findings come in. It turns the
[deployment tool proposal](deployment-tool.md), accepted in principle
(`D-270`), into a bounded milestone. The proposal stays the reference for
_what_ the deployment must do. This plan says in what order it is built,
in what language, and which steps need evidence from the host or the
owner's approval.

The milestone ends when a private staging site runs an artifact built and
installed by the tool, a rollback and a restore have been rehearsed there,
and the owner has the evidence to decide on Cornelia's usability exercise
(`D-079`). Production is not part of it.

## 1. Fixed points

From the proposal, as the owner accepted it (`D-270`):

- One artifact per exact commit, identified by commit and SHA-256, with a
  manifest of its provenance, platform and migrations. The archive staging
  accepted is the archive production receives.
- Each target keeps its own configuration, secrets, database, storage and
  media across releases. Framework caches live with the release.
- Migrations are reviewed before they are applied, and each deploy has a
  rollback class.
- Database and media are backed up as one consistent set before any schema
  or data change, and an encrypted copy is kept off the host.
- A lock, a journal and a recovery path for an interrupted operation.
- The target's identity is checked independently of `APP_ENV` (`D-271`).
- The owner drives the first installation. CI holds no deployment
  credential, and no workflow deploys automatically, until owner-driven
  deployment, the scope of host access and recovery have been shown to
  work.
- **Catalog data is not a release.** Routine deployment never resets,
  reseeds or re-imports an existing target's catalog. Putting a catalog
  onto a target is a separate operation (see §7).

Refinements the owner asked for:

- Discover what the Hostinger account can do **early**, before the
  hosting adapter is designed in detail.
- Keep **read-only discovery** separate from a **host-side activation
  experiment**, which needs its own explicit authorisation.
- Plan local artifact work independently of how activation is settled on
  the host.
- **One CLI in this repository** with internal boundaries. No separate
  deployment platform, no plugin framework, and no dependency on
  unfinished NexusForge components.
- **CorneliaHull.com first** (the owner's guidance of 11 December): a
  robust, practical tool for this project and its actual host. Clean
  boundaries where they are cheap and natural, and none bought with
  significant complexity for the sake of later extraction. The owner
  intends to build an independent deployment tool later, informed by
  what this one and his other projects teach; this one does not try to
  be it.

## 2. The CLI: recommendation for review

### Language: PHP 8.4

| Option                             | For                                                                                                                                                                                                                                                   | Against                                                                                                                                                   |
| ---------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **PHP 8.4 (recommended)**          | The only runtime the host is sure to have, so the host-side helper and the local CLI share one language and its manifest and checksum code. Already in the dev stack, with PHPUnit and PHPStan. `sodium` (row 3) gives encryption without extra tools | Weaker than Go or Python for process and stream work; this is managed with `symfony/process` and small, tested wrappers                                   |
| Bash                               | Nothing to install                                                                                                                                                                                                                                    | Error handling, journaling and archive validation are hard to get right and harder to test                                                                |
| TypeScript on Node                 | In the dev stack                                                                                                                                                                                                                                      | On the host Node runs as a Hostinger-managed web app (§9), and npm cannot be run over SSH, so host-side work would need a second language                 |
| Go or Python                       | Good tooling for this kind of program                                                                                                                                                                                                                 | A new toolchain for the project. Python on the host is not established, and a Go binary on shared hosting is an unknown                                   |
| An existing tool (Deployer, Envoy) | Mature release switching                                                                                                                                                                                                                              | Built around symbolic-link switching, which Hostinger may not allow (row 12). Paired backups, journaling and target checks would still have to be written |

### Shape

- **Where:** `tools/release/`, with its own `composer.json` and lock, so
  that it is not part of the application's artifact and does not boot
  Laravel. It runs in the project's own PHP image (no host install), and
  through `make` targets like everything else.
- **Dependencies:** `symfony/console` and `symfony/process` only. SSH and
  copying go through the OpenSSH client, with the host key pinned in a
  `known_hosts` file kept in the repository. If the image lacks
  `openssh-client`, adding it is a project-local image change.
- **Host-side helper:** one PHP file with no dependencies. It is uploaded
  for each operation and its checksum verified before it runs. It does
  what must happen on the host: the lock, the journal, archive
  extraction, the release switch, the maintenance gate, dumps and
  checksums.
- **Internal boundaries:** plain PHP namespaces and interfaces, wired in
  one place:

    | Part        | Holds                                                                                                                | Knows nothing of   |
    | ----------- | -------------------------------------------------------------------------------------------------------------------- | ------------------ |
    | Core        | Artifact, manifest, inventory, archive validation, plan, rollback class, journal, state machine                      | Laravel, Hostinger |
    | Transport   | Running commands and copying files: OpenSSH, and a local container for rehearsal                                     | What it carries    |
    | Host        | The Hostinger layout, the release switch, the cron wrapper, the public-root rules                                    | This application   |
    | Application | Cornelia's cache builds, health checks, media inventory, writer drain, and the mail and Stripe rules for each target | The host           |
    | Backup      | Dump, media set, encryption, verification, restore drill                                                             | Which host         |

    These are folders and namespaces that keep the code readable, not a
    framework. An interface exists only where there are two
    implementations now (the transport: SSH, and a local container for
    tests). Nothing is generalised for other projects or hosts; what
    staging and production teach goes into the owner's later,
    independent tool, not into this one.

### Commands

| Command                                                   | Does                                                                                                                                                                                                              | Changes anything       |
| --------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------- |
| `discover <target>`                                       | The read-only capability probe of §5, written to a local report                                                                                                                                                   | No                     |
| `build <commit>`                                          | Builds the artifact from a clean checkout of that commit; writes the archive, its manifest and its SHA-256                                                                                                        | Local files only       |
| `inspect <archive>`                                       | Validates the archive against its manifest and inventory, and prints what it holds                                                                                                                                | No                     |
| `status <target>`                                         | The target's identity, active and kept releases, migration ledger against the active release, maintenance and lock state, the last journal entries, any unfinished operation, backup sets, disk and file headroom | No                     |
| `plan <target> <archive>`                                 | What a deploy would do: pending migrations, rollback class, backup, checks. Records the expected state the deploy must find                                                                                       | A local plan file      |
| `deploy <target> --plan <file>`                           | Carries out a plan, refusing if the target is not in the state the plan expected                                                                                                                                  | Yes                    |
| `install <target> --plan <file>`                          | First installation on a target verified to be empty (a separate operation, as the proposal says)                                                                                                                  | Yes                    |
| `rollback <target> --to <release>`                        | A code-only switch back, where the rollback class allows it                                                                                                                                                       | Yes                    |
| `recover <target>`                                        | Reads the journal after an interruption and reports, or completes, what is safe to complete; otherwise leaves writes gated                                                                                        | Only when safe         |
| `backup <target>`, `backup verify`, `restore-drill <set>` | A consistent set; its verification; a restore into a disposable local target                                                                                                                                      | `backup` pauses writes |

The target, the archive's digest, the expected current release and the
migration assessment are always given explicitly. `status`, `discover`,
`inspect` and `plan` are safe to run at any time.

### Testing

- **Unit tests (PHPUnit), in `make ci`:** manifest and inventory, archive
  validation (escaping paths, links, unexpected members and types),
  rollback classification, the state machine and journal recovery at
  every step.
- **A rehearsal stack (Podman, a separate profile, `make
  release-rehearsal`):** a Hostinger-shaped target with SSH, PHP 8.4, a
  web server honouring `.htaccess`, MariaDB 11 and cron, holding a
  private root and a fixed public root. The proposal's cases run here:
  deploy A, write, deploy B, compatible rollback, a wrong target, two
  deploys at once, a corrupt archive, a full disk, a failed backup, an
  interrupted switch, a migration that fails part way, a wrong key, and a
  clean restore. The existing Playwright smoke tests run against it.
- **What the rehearsal cannot show** is the real host's behaviour. That
  comes only from §5 and the staging rehearsal.

## 3. Workstreams

| #   | Workstream                                         | Can start                                                | Needs host evidence                | Needs the owner                                                  |
| --- | -------------------------------------------------- | -------------------------------------------------------- | ---------------------------------- | ---------------------------------------------------------------- |
| 1   | Early Hostinger capability discovery               | As soon as the owner can sign in                         | It produces it                     | To run it, or authorise read-only access; nothing is changed     |
| 2   | Artifact build and inspection                      | Now, on approval of this plan                            | No                                 | Approval of the plan                                             |
| 3   | Hosting activation feasibility                     | After 1, with a small probe pair (no application needed) | It produces it                     | **Explicit authorisation** of the experiment                     |
| 4   | Deployment CLI                                     | Core and transport now; the host part after 3            | For the host part                  | Approval of the plan                                             |
| 5   | Environment isolation, secrets and configuration   | The application side now; provisioning after 1           | Database users, folders, subdomain | Subdomain, databases, Doppler `stg`, any service token (`D-078`) |
| 6   | Migration safety, maintenance, writer coordination | Now, locally                                             | Verified in 3 and 9                | No                                                               |
| 7   | Consistent backups, rollback and restore           | Now, locally                                             | Dump privileges (1)                | Off-host destination, retention, recovery targets (`D-077`)      |
| 8   | Disposable local verification                      | With 2; grows with 4, 6 and 7                            | No                                 | No                                                               |
| 9   | Private staging installation and hosted checks     | After 1 to 8                                             | Yes                                | Staging plan approved; the go-ahead to install                   |

### 1. Early Hostinger capability discovery

The minimal checklist in §5, run with the owner's own access. It fills
in [hosting-verification.md](../hosting-verification.md) with what was
**observed**, apart from what is documented. It changes nothing on the
account. **Exit:** the observed rows recorded, and a short note on what
they mean for the layout (release switch, private root, cron, dumps).

### 2. Artifact build and inspection

`build` and `inspect`, run in the dev stack: a clean checkout of the
commit, `composer install --no-dev` from the lock, the Vite build, the
inventory and exclusions the proposal lists, the manifest (commit, lock
hashes, platform, migrations with their content hashes) and the digest.
The build is repeatable: the same commit gives the same inventory.
Smoke-tested with throwaway configuration. **Exit:** an archive of the
integration candidate, inspected, with a test that a tampered or
incomplete archive is refused.

### 3. Hosting activation feasibility

The experiment in §5.2, on a throwaway subdomain or folder, with the
owner's authorisation for that experiment alone. It settles how a fixed
public root reaches a private release, whether the switch is atomic for
PHP and static files, how cron finds the active release, and whether the
private root is really out of reach. **Exit:** one chosen activation
mechanism with its evidence, or a recorded finding that the account
cannot serve the layout safely, which goes back to the owner (proposal,
"Hostinger layout").

**Done in part (11 December, on staging, by the hosting session):** the
switch and the reach of the private folder are settled; the candidate is a
fixed public folder whose front controller reads a private pointer file
(`D-285`, [hosting verification](../hosting-verification.md#observed-on-the-account-11-december-2026)).
Cron fires every minute and was not cut off in 5½ minutes (experiment
3); how it finds the active release follows from the pointer, and is
untested.

### 4. Deployment CLI

The commands of §2 in the order `inspect`, `status`, `plan`, `deploy`,
`rollback`, `recover`, then `install`. Core and transport are written and
tested against the rehearsal stack before the host part exists. The host
part follows the mechanism chosen in 3. **Exit:** every command tested in
the rehearsal stack, including the failure cases.

### 5. Environment isolation, secrets and configuration

- **In the application** (small, reviewed changes): a target identity
  read from configuration (for example `SITE_TARGET=staging` or
  `production`) that is separate from `APP_ENV` (`D-271`). With it,
  `site:check-mail` fails on the production target while `MAIL_ONLY_TO`
  is set, and requires it on staging. The Stripe rules refuse anything
  but test mode on the staging target.
- **On the host:** each target's database and user, folder, storage,
  `APP_KEY`, address and Doppler config, provisioned by the owner. The
  runtime configuration is written to a private file outside the
  release. A configuration change checks the target's identity and
  rebuilds the release's caches deliberately.
- **Exit:** a deploy refuses a wrong target in the rehearsal (a staging
  plan against the production identity and the other way round, a
  mismatched database, a missing marker).

### 6. Migration safety, maintenance and writer coordination

The migration inventory and rollback classes (proposal, "Deploy and
recover"). A maintenance gate that both the web entry and the cron
wrapper observe, returns a retryable 503 (Stripe's webhook included),
and waits for running requests and jobs to finish before the backup.
The cron wrapper drains the queue within a time limit and never
overlaps. **Exit:** in the rehearsal, a request in flight and a job
running both finish before the backup starts, and no new write is
admitted.

### 7. Consistent backups, rollback and restore

The backup contract of the proposal. Sets are encrypted with a public
key (libsodium sealed boxes), so the host can make a set but cannot read
one. The private key is held for recovery outside the host and outside
the application's secrets. Each set is verified (the dump restores, the
files match their checksums, the source photographs byte for byte), and
a restore drill brings it up in a disposable local target with mail,
Stripe and the queue quarantined. **Exit:** a set taken in the rehearsal,
copied off the machine it was made on, restored elsewhere, and checked
(sign-in, photographs, orders).

### 8. Disposable local verification

The rehearsal stack of §2, grown with each workstream, and the place
where `make ci` and the Playwright smoke tests run against an installed
artifact. **Exit:** the full list of the proposal's cases passing.

### 9. Private staging installation and hosted verification

After the owner approves the [staging plan](../staging-plan.md): the
first installation with the owner at the keyboard, then a second deploy,
a code-only rollback, a backup copied off the host and restored into an
isolated database and folder, and the hosted checks (HTTPS, privacy of
every address, cron, mail to the allowed list only, no indexing). Stripe
test mode follows separately, as the staging plan says. **Exit:**
staging ready for Cornelia's usability exercise, with what was seen
written down.

### What runs in parallel

- **Now, independently of the host:** 2, the core and transport of 4,
  the application side of 5, 6, 7 (locally) and 8.
- **Waiting for the owner only:** 1 (his access), then the
  authorisation for 3.
- **Waiting for host evidence:** the host part of 4, the host side of 5,
  and 9.

## 4. Order of work

1. The owner reviews this plan and the language (§7, decisions).
2. Workstream 1 as soon as he can sign in; meanwhile 2, then the core of
   4, with 8 alongside.
3. 6, 7 and the application side of 5, locally.
4. 3, once authorised, with the evidence of 1.
5. The host part of 4.
6. 9, once the staging plan is approved.

A CI workflow that deploys, and credentials held by CI, are considered
only after 9 has shown that owner-driven deployment, the scope of host
access and recovery all work.

## 5. Minimal Hostinger capability discovery

### 5.1 Read-only discovery

Nothing is created, changed or deleted on the account. Passwords and keys
are never pasted anywhere.

1. [Hosting verification §2.A](../hosting-verification.md#a-in-the-control-panel-hpanel),
   steps 1 to 8, in the control panel.
2. [Hosting verification §2.B](../hosting-verification.md#b-over-ssh)
   over SSH, **without its `symlinks` line**, which creates a temporary
   folder and belongs to 5.2.
3. Added for deployment, also read-only:
    - Where the home directory and each domain's public folder really are
      (`realpath`), and whether a folder beside the public one is
      reachable from PHP (`open_basedir`).
    - The web server and its version, from a response's headers.
    - `disable_functions` for the web and for the command line (whether
      `proc_open`, `exec` and `flock` are usable).
    - The PHP binary cron uses, and whether `php` on the command line is
      the same version.
    - The dump tool (`mariadb-dump` or `mysqldump`) and the grants of an
      existing database user (`SHOW GRANTS`).
    - Whether `tar`, `gzip`, `sha256sum` and `openssl` exist.
    - Disk and file-count use and limits (row 16).
    - For server rendering (§9), in the control panel: whether the plan
      offers Node.js web apps, its website limit and how much of it is
      used, the Node.js versions offered, and the plan's process and
      memory limits on the resource-usage page.
4. [Hosting verification §2.D](../hosting-verification.md#d-added-by-the-security-reviews),
   the items that can be read.

### 5.2 Activation experiment (separately authorised)

Steps 1, 2 and 4 were done on 11 December on staging (§3, `D-285`), and
cron's timing in a separate experiment (step 3 in part); step 5 is not
needed (`D-282`).

On a throwaway subdomain or folder, removed afterwards; never on the
domain's live folder. Each step is small and reversible:

1. Two tiny releases (a PHP page and a static file each) in a private
   folder, and the switch between them by the candidate mechanism
   (symbolic link, or a fixed public root that includes a private
   selector). The first request after each switch, and after switching
   back, serves the matching PHP and static file.
2. A private folder beside the public one cannot be reached over HTTP.
3. A cron job runs the selected release's PHP every minute, and a lock
   file is seen by both the web and cron.
4. The `symlinks` probe of §2.B.
5. Only if server rendering is still in question after §9's reading:
   a throwaway Node.js web app on its own subdomain running the
   server-rendering bundle, to measure whether the PHP site can reach
   it, how long a render takes, how long the first request after an idle
   stop waits, and how its deployment is triggered.

The fuller list (password protection, a maintenance window, a dump with
real grants, a restore) belongs to the staging rehearsal
([hosting verification, deployment rehearsal checks](../hosting-verification.md#deployment-rehearsal-checks)).

## 6. Branch integration

Today (11 December): `origin/main` holds Phases 1 and 2. Draft pull
requests #10, #11 and #12 stack Phases 3, 4 and 5. `design-refinement-themes`
sits on `phase-5-shop` and is not pushed. The fix that `phase-3` and
`phase-4` hold apart from it (`61e714a`, and a merge) is already in it as
an identical change. Dependabot's #9 is open.

Authorised on 11 December (`D-281`): steps 1 and 2. Nothing may be
merged yet.

1. Push `design-refinement-themes` and let GitHub's CI run on it; local
   and GitHub results can differ.
2. Start the deployment work on a new branch from it
   (`deployment-engineering`). The staging candidate is a commit on that
   branch that passes CI.
3. When the owner asks, open two more draft pull requests so that every
   branch is reviewed in the stack: the refinement
   (`design-refinement-themes` into `phase-5-shop`) and the deployment
   work (`deployment-engineering` into `design-refinement-themes`).
4. Once staging has served Cornelia's usability exercise and the owner
   accepts Phases 3 to 5, the refinement and the deployment work,
   integrate into `main` in order, each with the owner's approval and
   CI passing after each retarget: #10 (Phase 3), then #11 (Phase 4) and
   #12 (Phase 5) retargeted to `main`, then the refinement, then the
   deployment branch. This keeps one pull request per phase as the brief
   says. The alternative, one pull request of the deployment branch that
   closes #10 to #12 as included in it, is not recommended. Squashing is
   not either: the branches build on one another, and squashing an
   earlier one would set every later one in conflict.
5. Close or rebase #9 after that.

## 7. The Atelier Catalog workstream

It runs apart from this one. Neither waits for the other. They meet at
three points:

- **Releases never carry or change catalog data** (§1). A catalog bundle
  is applied to a target as its own operation, after its own review.
- **Backups cover the catalog** like any other data. A restore therefore
  brings back the catalog as it was at that point.
- **Target identity (5)** is what a future bundle application will check,
  so that a bundle meant for staging is not applied to production.

Until the website's receiving and application mechanism exists (`D-277`;
no bundle can be applied without it), a new target starts with
an empty catalog and the owner's account (the proposal's first
installation). Nothing in this milestone imports a catalog.

## 8. For the owner to decide

1. This plan, and PHP for the CLI (§2).
2. Running the read-only discovery (§5.1), or authorising it.
3. Later, the activation experiment (§5.2), on which subdomain or folder.
4. The off-host backup destination, how long sets are kept, and the
   recovery point and time to aim for (`D-077`).
5. The branch integration (§6), starting with pushing
   `design-refinement-themes`.
6. Server rendering in production (§9), once the account has been read.

## 9. Server-side rendering on Hostinger

The owner's guidance of 11 December: Hostinger appears to support
Node.js; investigate before deciding whether to keep, adapt or disable
server rendering (`D-272`).

**Today.** Pages are rendered on the server in development, by Inertia's
rendering process beside the site (`config/inertia.php`). Without it, a
page is drawn in the browser and the first response carries a short
notice for browsers without JavaScript (`D-151`). The page title,
description and link-preview tags are written by PHP in the root
template either way, so search results and link previews do not depend
on it. What server rendering adds in production is a first paint before
the scripts run, and pages that can be read without JavaScript.

**What Hostinger documents** (read on 11 December 2026; not yet observed
on the account):

- Node.js web apps are offered on its web and cloud hosting plans. Each
  is **a website of its own**, on a domain or subdomain, counted against
  the plan's website limit; a PHP site cannot be switched to Node.js in
  place.
- An app **cannot listen on a port of its own**: requests reach it
  through Hostinger's routing. A private, local address for the PHP site
  to call is therefore not offered; the PHP site would call the app's
  public address.
- One long-running process per app, **stopped after a period without
  traffic** and started by the next request; restarted after a crash. A
  request is stopped after 120 seconds. Background workers and endless
  timers are not supported.
- The process limit counts every process and thread on the plan, PHP's
  included; at the limit, sites answer 503.
- Deployment is Hostinger's own: from Git, a template or an uploaded
  archive, with Hostinger installing the dependencies and running the
  build; triggered in the control panel, by Hostinger's CLI or API. Two
  earlier deployments are kept for rollback. (This said npm cannot be
  run over SSH. The account shows otherwise: `node` and `npm` run by their
  full paths. What is missing is anything to keep a process running.)

**What that would mean here.** Keeping server rendering would need a
second website for the rendering process, reached over its public
address from every page view; a render path open to anyone who finds
it; a slow first page after each idle stop; and a second deployment
channel, built by Hostinger from source, that must switch in step with
the PHP release, or pages would be rendered by one version and run by
another. Inertia falls back to drawing the page in the browser when the
rendering process does not answer, so a failure would cost speed, not
the page.

**Decided (`D-282`, the owner, 11 December):** staging and production run
without server rendering at first, and the initial hosted deployment has
no Node.js runtime. The configuration says so: `INERTIA_SSR_ENABLED`
defaults to off when `SITE_TARGET` is `staging` or `production`, and
`site:check-target` reports a fault if it is on there. Releases are built
with `vp build` and carry no server bundle. Server rendering stays
possible: development keeps it, and turning it on later is a setting and
a build step. Still to verify on the host, without it: the title,
description and link-preview tags PHP writes, link previews as social
sites fetch them, what search engines can read, and the first render on
real devices.

**The recommendation that led to it:** run production without server rendering at first, as the
development site would without its rendering process, and keep the
option open. Revisit it if the account shows a private and warm path,
or if real devices show the first paint without it is not good enough.
Turning it off changes no page: an artifact built without the server
bundle (`vp build`, not `build:ssr`) is never rendered on the server,
since Inertia skips rendering when it finds no bundle; the setting in
`config/inertia.php` can also say so outright. The separate
server-rendering check (`D-268`) is wanted only if rendering is kept.

Sources: [Node.js hosting overview](https://docs.hostinger.com/node.js/overview),
[Node.js limits for web and cloud plans](https://www.hostinger.com/support/hostinger-node-js-limits-for-web-and-cloud-plans/),
[creating a Node.js app](https://docs.hostinger.com/node.js/creating-an-app),
[deploying a Node.js website](https://www.hostinger.com/support/how-to-deploy-a-nodejs-website-in-hostinger/),
[deployments](https://docs.hostinger.com/node.js/deployments).

## 10. Progress and the hosting checkpoint

### Built (11 December, `deployment-engineering`)

Workstream 2 and the foundation of workstream 4, in `tools/release/`
([README](../../tools/release/README.md)):

- **The CLI**, with its own Composer project (Symfony Console and Process
  8.2; PHPUnit 12 and PHPStan for development only), run in the dev
  stack through `make release`. It never boots Laravel and shares no
  packages with the application.
- **`build <commit>`**: the commit as committed, production Composer
  packages and the Vite build from the locks, in a temporary folder with
  an environment the tool makes (throwaway settings, SQLite in memory,
  nothing from Doppler). An explicit package policy; a symbolic link or
  special file stops the build. A deterministic ustar archive, its
  SHA-256 and its manifest (commit, commit time, tool versions, PHP and
  extensions needed, lock hashes, migrations with hashes, every entry
  with mode, size and SHA-256). Then inspection, and a smoke check that
  unpacks it and builds Laravel's caches with throwaway storage.
- **`inspect <archive>`**: reads every byte without unpacking or running
  anything, and refuses links, special files, extended headers, unsafe
  paths and modes, duplicates, misordered folders, trailing data, an
  archive over its limits, any difference from the manifest, anything
  outside the policy, development packages and a wrong digest.
- **`Core`** (paths, the tar writer and reader, the manifest, two-pass
  extraction into a new folder) uses only PHP, so the host-side helper can
  carry it.
- **Tests:** 88 PHPUnit tests, most of them hand-made hostile archives and
  tampered manifests; PHPStan level 8. Both run in `make ci` and in a new
  GitHub CI job, which also builds and inspects each commit's archive.

**Evidence** (dev stack, 11 December): the archive of `1bc7047` (the
accepted refinement) holds 10,410 files, 47.0 MiB unpacked and 12.4 MiB
compressed, with 32 migrations; built in about a minute; it passed
inspection and the smoke check. Built a second time from scratch it was
the same byte for byte (SHA-256 `4029e24a…`). A copy with one byte
changed inside one file was refused, naming that file. `tar` and
`sha256sum -c` read the archive and its digest file.

### Built after the checkpoint (11 and 12 December)

The owner's checkpoint continuation of 11 December authorised the
host-independent rest. On `deployment-engineering`:

- **Backups** (`backup keygen`, `seal`, `verify`): a set's members (the
  database dump, the media) are streamed through libsodium's secretstream
  (XChaCha20-Poly1305) in 64 KiB chunks, each bound to its set and
  member, under a key sealed to the owner's recovery public key. Memory
  stays flat: sealing and verifying 200 MiB used under 0.5 MiB more than
  at rest. Without the private key, `verify` checks sizes and digests; with
  it, every chunk's authentication. The private key belongs on the
  owner's machine, never on the host or in Doppler. The set's plain
  description is not signed, so an edit to it is caught only with the
  key.
- **`plan`**: compares the release to deploy with the target's current
  one, using reviews of migrations the release carries
  (`database/migration-reviews.json`, valid only for the exact bytes
  reviewed). It gives the rollback class (none, compatible, incompatible,
  uncertain), refuses an uncertain plan (an unreviewed, re-reviewed,
  changed or removed migration), asks for acknowledgement of an
  incompatible one, says a verified backup comes first when anything
  migrates, and records the migrations the target must be found with.
- **The lock, the journal and recovery**: an exclusive, non-waiting
  `flock` naming its holder; an append-only journal, each record flushed
  to disk before its step, a torn last record read as not knowing; and an
  assessment that fails closed (`recover --journal`, which changes
  nothing): a migration begun and not finished keeps writes paused for
  the owner, and no outcome reopens a database the journal is unsure of.
- **Target identity** in the application (`D-284`): `SITE_TARGET`, the
  Stripe and mail rules for each target, server rendering and indexing
  defaults, `site:check-target` and `site:mark-target`.
- **The host-matched database** ([host-matched-database.md](../host-matched-database.md)):
  MariaDB 12.3.4 with a 20-second idle timeout and READ COMMITTED,
  disposable, for the test suite.

### Built on 12 December: reaching a target

The owner's continuation of 12 December asked for the rest of the
deployment capability without contacting the host. On
`deployment-engineering` (details in the [README](../../tools/release/README.md)):

- **The host-side helper**, one dependency-free PHP file built from
  `Core`, `Host`, `Operation`, `Backup`, `Remote` and the inspector, the
  same byte for byte each time. Each operation sends it to the target's
  `incoming/` and runs it with the digest it built; the helper hashes
  itself first and refuses to run on a mismatch.
- **Transports:** OpenSSH, with the host key pinned (since the staging
  preparation, in the file the target names, `targets/staging.known_hosts`
  for staging, ignored by git; until a key verified with the owner is
  there, the tool refuses before connecting), and this machine.
- **Commands on a target:** `status`; `install` on a target found empty;
  `plan --from-target`; `deploy`, which refuses a target whose name,
  settings, database mark, active release or migrations differ from the
  plan, or an archive of another digest; `rollback`, by code alone where
  every migration since is reviewed as compatible; `recover --apply`,
  which finishes only what needs no judgement and removes a crashed
  backup's plaintext dump; `backup` with `--pull`. Each step journalled.
- **The rehearsal** (`make release-rehearsal`): the tool over SSH against
  a disposable target shaped like the account (one user, PHP 8.4 by the
  host's path with its disabled functions, `.htaccess`, cron, MariaDB
  12.3.4 with a 20-second idle timeout and READ COMMITTED), with real
  archives of this repository. Its network namespace has loopback only.

**Evidence** (12 December): 165 PHPUnit tests (end to end through the
helper over the local transport, among them every refusal, a migration
failing part way, failed checks, a switch whose end is unknown, a failed
backup and a roll-forward after a rollback) and PHPStan level 8. The
rehearsal passed all 18 of its cases: an unpinned and a wrong host key
refused; install, then a second install refused; status; cron running
`schedule:run` and the queue; a write, then a deploy with backup and an
additive migration; a plan for production, a stale plan and a corrupt
archive refused with nothing changed; a backup that waited 8 seconds for
a request in flight; a second operation refused while one ran; a
compatible rollback and the roll forward; a helper killed with writes
paused, reopened by `recover --apply`; a failed backup that reopened the
site; a set pulled off the target, refused with the wrong key, restored
into another database (rows, the target's mark and a photograph byte for
byte); and a migration failing part way, which left writes paused and
which `recover` would not reopen.

**What the rehearsal cannot show:** LiteSpeed, the web server as another
user than PHP, CageFS, the host's process and connection limits and
Hostinger's cron. The staging installation shows those.

### Prepared on 12 December: the staging installation

The owner's "Private Staging Installation Preparation" of 12 December
asked for staging to be made ready to install, locally only, and for the
review's findings on the tool to be settled first. On
`deployment-engineering` (details in the
[README](../../tools/release/README.md); the runbook is
[staging-install.md](../staging-install.md)):

- **Nothing is served before it is checked.** `install` runs
  `site:check-target` after unpacking and before migrating, letting
  through only the two faults an empty database necessarily gives (its
  exact words; a change of wording fails closed), and the full checks
  after migrating and before the website gets its front controller. A
  first installation refused before migrating may be run again as it is;
  past that point the README describes the reset by hand.
- **The installation's own state is journalled.** Only the lock and the
  journal folders exist before the lock is held; the layout, the settings
  and the recovery key are made in the journalled prepare step; the
  target's readiness is checked before anything is made and again under
  the lock.
- **The website's own `.htaccess` lines.** A deploy, rollback or
  resolution refuses, changing nothing, when lines below the release
  marker are not exactly a kept release's rules (hPanel writing its
  password lines there after the installation, say).
- **The target's folders.** Plain absolute paths, never one inside the
  other, the private folder never inside a `public_html`; refused on the
  operator's side before anything reaches the host, and by the helper. At
  installation the website folder must be `APP_URL`'s host's
  (`…/domains/<host>/public_html`), and on staging its `.htaccess` must
  already hold the password protection.
- **The owner's way out of a closed verdict:** `recover --resolve=<verdict>
  --serve=<release>` records, in words, the owner's assertion that the
  database is fit for that release, then makes it current, checks it, and
  reopens only if the checks pass; a rollback is allowed from a release
  whose checks keep failing.
- **Leftovers of interrupted operations** (a release folder being
  unpacked, settings copies and uploads cut short, a backup's working
  folder, an unfinished set) are listed by `status` and removed under the
  lock by the next operation; commands discard what they sent whatever
  happens.
- **Smaller ones:** a target file asked for by name must carry that name;
  rollback and backup check the settings' `SITE_TARGET` and the
  database's mark; a deploy of the active release is refused; every write
  of a dump is checked and the dump read back through (a MariaDB dump
  must end with its client's "Dump completed" line); backup sets are
  sealed beside their place and renamed when checked, so an unfinished
  one shows as such; going back past more than one deploy that migrated
  is refused, as a review vouches only for the release its deploy started
  from.
- **New commands:** `install --check`, a preflight that changes nothing
  (the helper goes to its own folder in the account's home and is
  removed; the settings travel on its standard input), reporting what
  would stop the installation and the target's PHP, database, dump
  client, disk and website folder; `settings`, which changes an installed
  target's settings with writes paused, refuses another `APP_KEY`, keeps
  the previous file and puts it back if the checks fail.
- **The operator's path:** `make release-remote ARGS="…"` runs the tool in
  `containers/operator` (PHP 8.4 and an SSH client) with the owner's SSH
  agent through its socket (it refuses without one holding a key), and
  with `RELEASE_SETTINGS=<Doppler config>` puts that config's settings in
  a private, read-only folder that is removed on exit. Target files and
  pinned keys can no longer be committed (`targets/.gitignore`).

**Evidence** (12 December): 179 PHPUnit tests (among the new: the
preflight changing nothing; staging refused without its password or on
another host's folder; a faulty setting refused before migrating, then
the installation run again; a fault found once migrated leaving the
website untouched; nested folders and a misnamed target file refused;
lines below the marker; settings applied, another `APP_KEY` refused, a
failing change put back; an uncertain database and an unreadable journal
resolved by the owner; a rollback from failing checks and one past two
migrating deploys refused; a redeploy of the active release refused;
leftovers reported and removed; backup and rollback refusing another
target's settings) and PHPStan level 8. The rehearsal passed all 31 of
its cases, staging's settings with the shop off and no Stripe setting,
behind Apache basic authentication set up before the installation: the
host-key refusals; the preflight refusing staging without its password,
then ready (MariaDB 12.3.4 reachable and empty, PHP 8.4.28 with every
extension the release names, `mariadb-dump` found, disk) and making
nothing; a faulty `APP_URL` refused before migrating (no table, nothing
served, no settings copy left), then the same installation run again;
the preflight after it saying why not; cron; an unpacking killed part
way (nothing changed, its folder reported, then removed by the deploy);
deploy B; refusals, lines below the marker among them; requests in
flight and two operations at once; rollback and forward, the owner's
lines kept and anonymous requests answered 401 throughout; settings
applied, an `APP_KEY` change refused, a failing change put back; a
killed helper; a failed backup; a set pulled, checked and restored; a
migration failing part way, then `recover --resolve`; and the operator's
path: the wrapper refusing without an agent, with a path that is not a
socket and with an empty agent, then, with a throwaway agent holding the
rehearsal's key and a stand-in for `doppler`, a settings change through
a 0700 folder and 0600 file that were removed afterwards, and `make
release-remote ARGS="status …"`.

**Not shown by the rehearsal:** the real `doppler` and the owner's own
agent; LiteSpeed's reading of the password lines; hPanel's own wording
of them (the check looks for `AuthType` and `Require valid-user`).

### What waits for the host

Each needs the owner's authorisation for its experiment or the staging
installation:

| Work                                                                                | Waits for                                                                                                                                             |
| ----------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| The deploy's host part: unpack, front controller, pointer, asset copy, storage link | Built and rehearsed locally; a rehearsal on staging                                                                                                   |
| The maintenance gate and draining writers                                           | The front controller (a shared `flock` there and in cron; observed to work, `flock` both ways)                                                        |
| The cron wrapper (scheduler and queue)                                              | Built and rehearsed locally; the one hPanel entry, which `install` prints                                                                             |
| The database dump, restore and the migration ledger check                           | Built and rehearsed locally on MariaDB 12.3; repeating them on staging                                                                                |
| SSH to the host                                                                     | The host key verified with the owner and pinned in `targets/staging.known_hosts`; the wrapper reaching the owner's SSH agent is rehearsed locally     |
| Off-host backup copies                                                              | The owner's choice of destination; the hosting report suggests pulling with `rsync`                                                                   |
| The database connection limit (about 20 new a second)                               | The retry and lazy thumbnails are built ([database connections](database-connections.md)); whether the Studio list meets the limit is seen on staging |
| CDN, the visitor's address, protected files                                         | Production only; untested                                                                                                                             |
| Promotion from staging to production                                                | All of the above, and `D-283`'s decision on isolation                                                                                                 |
