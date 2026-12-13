# Deployment tool for Cornelia Hull Art

**Status:** accepted in principle by the owner on 11 December 2026
(`D-270`), with the refinements recorded there; implementation is not yet
approved. The order of work, the CLI and the discovery of the host's
capabilities are planned in
[deployment-engineering.md](deployment-engineering.md), which replaces the
build order at the end of this document. This design covers private
staging and the eventual production deployment. The hosting account has yet to be checked,
and the staging and production approval gates still apply (`D-071`, `D-072`,
`D-123`).

## Release and deployment identity

Build once from an exact commit that passed CI. Package the Laravel app,
locked production Composer dependencies, compiled Vite assets and their
manifests. Build in an isolated checkout with PHP 8.4 and locked Node
dependencies. Use an explicit package inventory and validate the resulting
archive. Build and smoke-test with disposable configuration. Release archives
exclude `.env`, cached configuration, data, uploads, hot files, source maps,
test results and development dependencies. Hostinger only needs to run the
resulting PHP application and its scheduled commands.

Identify the artifact by full commit SHA and SHA-256 of the archive. Use a
readable release directory name, such as a UTC timestamp and short SHA. Include
a manifest with the build run, commit, lockfile hashes, required platform and
inventory of migrations with content hashes. Check archive provenance against
the trusted build workflow and verify the same digest again after transfer.
GitHub artifact attestations are available for this public repository. GitHub
Actions artifacts can expire, so retain any production candidate still eligible
for promotion and the known-good recovery artifact under an explicit retention
policy. [GitHub artifact attestations](https://docs.github.com/en/actions/how-tos/secure-your-work/use-artifact-attestations/use-artifact-attestations),
[GitHub retention settings](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/enabling-features-for-your-repository/managing-github-actions-settings-for-a-repository).

An optional annotated version tag can name a milestone such as the public
launch. A tag does not trigger a deploy. Use SHA and digest for ongoing UAT
iterations and for selecting a rollback target. Promote the exact archive
accepted on staging to production. If the approved production source differs,
build and stage that new commit before promoting it. Record the staging
acceptance, release and backup identifiers, and the outcome per environment.
The expected current release and migration review belong to the deployment
plan for each target. Staging and production can start at different releases
even when they receive the same archive.

## What to carry forward

| Reference                                                                                                                                                         | Carry forward                                                                                                                                                                                                 | Evidence and limits                                                                                                                                                                                                                                                                                                                                   |
| ----------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Flow Life Commons (`docs/adr/0027-release-and-deployment-model.md`, `docs/runbooks/deployment.md`, `scripts/commands/release.sh`)                                 | Exact-ref builds, inspectable artifacts, versioned directories, one atomic activation, release-local framework caches, migration review against what is actually deployed                                     | The build/inspect CLI exists and the release switch was observed on the Commons cPanel host. Production deployment is still a manual runbook. Its recovery rehearsal and host measurements do not establish Hostinger behaviour.                                                                                                                      |
| Intechral Client Portal (`docs/operations/release-build.md`, `staging-first-install.md`, `staging-acceptance.md`, `backup-and-recovery.md` in `docs/operations/`) | Host/platform preflight, a private staging install in deliberate steps, cron coordination, paired and encrypted backup sets, an independently recorded digest, key verification and disposable restore drills | The archive build and recovery tooling have local rehearsal evidence. The first-install procedure documents a different hosting account. Its online attachment backup relies on immutable committed files. Cornelia's public photo copies can be removed and regenerated, so that snapshot algorithm needs a separate consistency proof before reuse. |

## Hostinger layout and target isolation

Keep each site's application outside every served root. Use the same
activation mechanism on staging and production so UAT exercises the
production path. Hostinger documents a fixed `public_html` for Web and Cloud
hosting and says symlink support depends on the plan and configuration. Start
by probing a fixed document root with a private release selector that changes
via an atomic rename on the same filesystem. Prove that PHP and static files
both switch correctly on the first request and after rollback. Choose the
precise routing and link mechanism from the account results. If the account
cannot serve this layout safely, pause and revisit the hosting or adapter
choice. [Hostinger document root](https://www.hostinger.com/support/1583494-what-is-the-path-to-your-website-s-root-home-directory-and-how-to-change-it-in-hostinger/),
[Hostinger server access and symlinks](https://www.hostinger.com/support/which-file-transfer-and-server-access-options-are-supported-at-hostinger/),
[Laravel deployment](https://laravel.com/docs/13.x/deployment).

```text
<target-private-root>/
  incoming/                       verified archives awaiting preparation
  releases/<release-id>/         code, vendor, built public files, local caches
  current                         one atomic release selector for web and cron
  shared/                         runtime configuration, storage, locks, journal
<target-document-root>/           public entry point, approved assets and media
```

- Resolve the selected physical release once per request or scheduled run.
  A successful switch selects the new PHP entry and its matching Vite manifest.
  Keep the previous hashed bundles available long enough for open tabs and
  rollback. Verify stable URLs for icons, scenery, fonts and published artwork
  too. Preserve host-managed TLS and access files across deploys.
- Give each target a distinct deploy root, database and DB user,
  `APP_KEY`, storage root, canonical URL, host-only session cookie and Doppler
  config. Keep configuration and data shared across releases of the same
  target. The public `/storage/` surface reaches only the public disk and has
  directory listing and PHP execution disabled. Private originals and
  derivatives, release directories, backups, `.env` and `bootstrap/cache`
  are outside the web root. Archives and deployment cleanup never replace
  or delete shared data. Keep boot caches and compiled Blade views
  release-local so cache preparation cannot clear a serving release's files.
  Check that unpublished and withdrawn media remain unreachable, including
  via any host cache or alternate hostname.
- Keep `APP_ENV=production` for both targets so Laravel's production
  hardening applies. Verify target identity against trusted deployment
  settings and the effective runtime values, including `APP_URL`, database
  identity, storage roots, and a target-specific marker. On staging enforce
  debug off, secure cookies, no indexing, web-server authentication, and a
  nonempty valid `MAIL_ONLY_TO`. Initially keep Stripe unconfigured. If test
  payments are approved, allow only a test key in test mode and pass only
  the exact Stripe webhook route through staging HTTP authentication. Signed
  webhook verification remains mandatory. `StripeConfig` currently uses
  `APP_ENV` plus the stated mode and key type. A matched live key and live mode
  would pass on a staging instance running as `production`, so deploy preflight
  must enforce the independent target boundary.
- Doppler remains the source of truth. Provision a private host runtime
  configuration for PHP and cron, with restrictive permissions, separately
  from the code archive. An owner-approved config update must check identity
  and rebuild release-local caches deliberately. Preserve the application key
  across deploys. No token, config contents, credentials or buyer data goes to
  GitHub logs or artifacts. Use a pinned SSH host key and scope the deploy
  credential to the target. Separate SSH keys for the same Unix user can
  still reach the same files. Verify whether Hostinger can enforce a narrower
  privilege boundary. Until then, prefer owner-held SSH access over storing an
  account-wide key in CI. [Doppler service tokens](https://docs.doppler.com/docs/service-tokens).

## Deploy and recover

| Step                | Required behaviour                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| ------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Plan                | Read the target identity, live release, applied migration ledger, capacity (bytes and file counts) and runtime capabilities. Validate the artifact and show the pending migrations, planned backup, and rollback class. Review compatibility with the old code, data and pending jobs. Refuse unexpected target or schema drift.                                                                                                                                                                                                                                                                           |
| Prepare             | Transfer to a private incoming directory. Check the digest, validate the archive before extraction, and unpack to a new directory. Refuse escaping paths, links, unexpected members or unsafe types. Attach shared state and build release-local caches with host configuration once prerequisites are present. Run platform and configuration smoke checks. Recheck the expected release and migration inventory under the target lock before applying.                                                                                                                                                   |
| Quiesce and back up | Enter maintenance before admitting new writes. Both the web entry and the cron wrapper observe the maintenance state. Return retryable HTTP 503 for dynamic requests, including Stripe webhooks. Stop new schedule and queue work and wait for running requests and workers to finish. Back up and verify the database and durable media as one set, and confirm its off-host copy before the first schema or data change. Abort before changes if a writer is still active or the backup is incomplete.                                                                                                   |
| Migrate and switch  | Run only reviewed forward migrations against the identified target. On repeat deploys, use ordinary migration commands rather than resetting or seeding the DB. Confirm the resulting ledger, finish any cache work that depends on the schema, atomically switch the selector, then run CLI and serving checks. Keep the previous release. Laravel's `optimize:clear` and `cache:clear` can clear the live cache store that carries rate limits and locks. Rebuild the individual caches in the prepared release. [Laravel optimization commands](https://laravel.com/docs/13.x/deployment#optimization). |
| Reopen and check    | Check the effective release, DB and media paths before reopening. Immediately smoke-test TLS, `/up`, a page that queries the database, its compiled assets, and a known published photo when present. Check the expected auth and privacy rules, verify cron resumes using the new release, and confirm reconciliation resumes when payments are enabled. Keep the release check read-only with respect to product data. Record results in the private journal.                                                                                                                                            |

Use a host-side deployment lock even if GitHub serializes deployment jobs.
Verify a writer-drain mechanism in the host rehearsal. One candidate is a
shared file lock used by dynamic requests and cron, with an exclusive lock
for the deploy process once the maintenance gate stops new admissions. An
ordinary Laravel maintenance flag blocks new work at its entry boundary and
does not wait for requests that already passed it. Any separate operational
commands that write to the target must observe that boundary as well. Give
cron a bounded schedule and queue-drain wrapper, using the actual CLI PHP
path and preventing overlap. The existing dev stack runs `schedule:work` and
`queue:work` separately, and `routes/console.php` does not drain the queue.
Measure queue limits against photo jobs on the host.

Journal completed phases and mark migration or activation intent before
starting the step. A rerun after an interrupted SSH session reconciles the
actual selector and migration state before changing anything. If a migration
started and its outcome is unclear, leave writes gated and surface the
recovery decision. A failed archive check, partial upload or backup failure
before any change leaves the serving release eligible to reopen. Never let a
generic error handler reopen an uncertain database, prune the last-known-good
release, or restore over production. Treat first install as a distinct
operation with an explicitly verified empty target and a holding response
until acceptance. Owner bootstrap and the initial catalog import are separate
operations.

| Rollback class              | Recovery                                                                                                                                                                                                                                                                                                                                                                             |
| --------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| No schema or data migration | Switch to the retained release after confirming the shared configuration, media and queued work still suit it. Keep the database and storage.                                                                                                                                                                                                                                        |
| Previous release compatible | Use the same code-only switch after verifying the **actual** post-migration state matches what was reviewed. Prove this on staging with writes made through the new code, then read them through the old code.                                                                                                                                                                       |
| Incompatible or uncertain   | Keep the target in maintenance and prefer a reviewed forward fix. A clean, verified restore has a separate owner decision. MariaDB DDL can implicitly commit, so a partially failed migration cannot be treated as a transaction that rolled back. [MariaDB transaction and DDL behaviour](https://mariadb.com/docs/server/reference/sql-statements/transactions/start-transaction). |

Prefer additive, backwards-compatible migrations and postpone removal of old
structures until older code and queued work have been retired. Review data
transformations as well as DDL. The migration that
[remaps retired theme slugs](../../database/migrations/2026_12_09_100000_remap_retired_theme_setting.php)
changes what the previous code can read even though the table layout stays
the same. A restore to a pre-deploy point can discard later orders, content,
account changes and audit events. Preserve the
failed state first. Restore the paired DB and media into clean isolated
targets, validate their inventory and the matching key, then decide how to
reconcile writes before any production cutover. Keep payment side effects in
view: Stripe can retry failed deliveries, but it may already have received
success for events missing from a restored database. Compare captured payments,
refunds, stock and holds and run the application's reconciliation process before
reopening commerce. [Stripe webhook delivery and retries](https://docs.stripe.com/webhooks#automatic-retries).

## Backup contract

- Each set includes a MariaDB dump, all durable private files including the
  untouched source photos, and the storage needed for corresponding published
  media. Include generated sizes initially to make restores predictable. Exclude
  only inventoried scratch and generated files with a tested regeneration path.
  Keep pending jobs and other durable DB state during routine deploys. A restore
  drill quarantines outbound mail, Stripe and queue processing so restored work
  cannot repeat real side effects.
- Initially take a paired snapshot with writers paused and no competing DDL.
  Verify engines and dump flags on Hostinger. An InnoDB transaction snapshot
  covers database rows alone. The write pause is what makes the media and DB
  correspond. Verify referenced files, archive contents and checksums, including
  source-photo integrity. Document the exact coverage of any overridden photo
  disk root. [MariaDB dump documentation](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump).
- Export an encrypted set to an independent, private destination, using a
  backup credential separate from the application and deploy credentials.
  Record the digest independently and verify remote completion. Record the
  release, migration inventory, capture time, key identity and a decryption
  test value without putting the key in the data archive. Keep recovery access
  to the matching `APP_KEY` through Doppler and an approved recovery procedure.
  Rehearse restore with byte checks on original photos and functional checks
  for sign-in, photo visibility and the order ledger. Hostinger's backups are
  an additional recovery option. [Hostinger backup coverage and downloads](https://www.hostinger.com/support/5981435-how-to-download-backups-at-hostinger/).
- Use the same backup contract for the brief's nightly off-host backups. Measure
  the write pause, storage growth and full restore time before launch. Agree on
  acceptable recovery point, recovery time, backup destination and retention
  with the owner. If full backups exceed the deployment window, investigate
  encrypted incremental file backup with a validated final pass under the
  write gate before adopting an online method.

## Build order and extraction boundary

_Superseded as an order of work by
[deployment-engineering.md](deployment-engineering.md) (`D-270`): the host's
capabilities are discovered first, read-only, and an activation experiment
is authorised separately. The steps below remain the content of the work._

1. **Local tooling.** Build and inspect an archive in the project dev stack
   and CI. Start with a repository CLI exposing `build`, `inspect`, `plan`,
   `deploy` and `rollback`; add backup verification and a restore drill with
   the backup work. Keep operator input explicit, especially the target,
   digest, expected current release and migration assessment. Keep any GitHub
   Actions workflow a thin, manually dispatched wrapper from a protected
   ref with a protected production environment and non-cancelling deploy
   concurrency. Keep the workflow trusted independently of the candidate it
   installs. The owner drives the first host rehearsal. Enable CI-held
   credentials after the SSH scope and GitHub/Doppler approval questions are
   settled.
   [GitHub environment protection rules](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments).
2. **Local rehearsal.** Exercise the release cycle in disposable containers
   with a Hostinger-shaped public/private layout, MariaDB and synthetic data.
   Build A, deploy A, create an artwork with a source and derivatives, a Studio
   account and shop/order fixtures, then deploy B and check their identities
   and bytes. Write through B and prove the compatible rollback still sees
   those writes. Also rehearse a wrong target, concurrent deploy, archive
   corruption, full quota or failed backup, interrupted cutover, failed
   partial migration, wrong key and a clean restore. Run `make ci` and use
   the headless browser for the served gallery and Studio smoke tests.
3. **Host probe and approved staging rehearsal.** Use
   [hosting verification](../hosting-verification.md) to prove SSH, PHP
   (web and cron), MariaDB dump and restore privileges, realpaths and
   symlinks, web-root privacy, HTTPS, cron, disk and file-count headroom.
   Demonstrate the A/B switch, write drain, 503 response, private media and
   staging auth on the actual web server. Rehearse rollback and independently
   restore a staging backup to an isolated DB and media root before entrusting
   the site with real work. Then use the [staging plan](../staging-plan.md)
   for family UAT, including safe mail and the separate Stripe test checks.
4. **Production.** Install the digest accepted on staging after the owner
   approves the launch. Schedule a short maintenance window for subsequent
   migrations, require the verified backup and rollback assessment, and
   perform the production smoke checks. Retain at least the active and
   last-known-good release, plus any release still needed for recovery, subject
   to verified headroom.

Keep archive validation, target checks, journaling and the deployment state
machine independent of Laravel and Hostinger. Keep SSH transport, Hostinger
paths and public-root behaviour in one adapter. Keep Laravel cache commands,
media inventory, application health checks and Stripe/mail rules with this
project. Extract the shared code after real staging and production use exposes
which interfaces hold up. A later SaaS can add versioned releases and change
the hosting adapter while keeping the same artifact and promotion contract.
