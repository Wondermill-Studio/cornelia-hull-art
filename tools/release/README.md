# Release tool

Builds and checks the release archives of this site. It is the
repository-local deployment CLI of
[docs/plans/deployment-engineering.md](../../docs/plans/deployment-engineering.md)
(`D-281`): `build`, `inspect`, `plan`, and the commands that reach a
target over SSH (`status`, `install` and its `--check`, `settings`,
`deploy`, `rollback`, `recover` and its `--resolve`, `backup`), with the
backup set commands. They have run against the disposable rehearsal
target (below), never against the real host: the staging installation
waits for the owner's approval, and no host key is pinned yet.

It is kept apart from the application: its own `composer.json` and lock
(Symfony Console and Process; PHPUnit and PHPStan for development), its
own `vendor/`, and it never boots Laravel. Run it in the dev stack:

```sh
make release ARGS="build"                 # the release of HEAD
make release ARGS="build 1bc7047"         # of any commit git can name
make release ARGS="inspect releases/cornelia-hull-art-….tar.gz"
make release ARGS="plan releases/NEW.tar.gz --target=staging --from=releases/OLD.manifest.json"
make release ARGS="recover --journal=path/to/journal.jsonl"
make release-test                         # its tests and static analysis (part of make ci)
make release-rehearsal                    # every operation against a disposable target (below)
```

On a target (`staging` reads `targets/staging.json`; see below), from
the operator's machine with `make release-remote` ("Operating a target"):

```sh
release status staging                                   # changes nothing
release install staging releases/A.tar.gz --check --env-file=…   # changes nothing
release install staging releases/A.tar.gz --env-file=… --recovery-public-key=…
release settings staging --env-file=…
release plan releases/B.tar.gz --from-target=staging     # reads what the target runs
release deploy staging releases/B.tar.gz --plan=releases/plans/B.staging.plan.json
release rollback staging --to=<release name>
release recover staging [--apply | --resolve=<verdict> --serve=<release name>]
release backup staging [--pull=<folder here>]
```

## What `build` does

1. Takes the commit from git as committed, into a new temporary folder:
   uncommitted changes and ignored files are never in a release.
2. `composer install --no-dev` and `npm ci` from the lock files, then the
   Vite build. Every step gets an environment made by the tool, not
   yours: throwaway Laravel settings, SQLite in memory, and nothing from
   Doppler, so no secret can reach a step or end up in a built file.
3. Packages what the [package policy](src/Artifact/PackagePolicy.php)
   lists: code, production packages, built assets, migrations and
   seeders. Never an environment file, cached configuration, storage,
   uploads, source maps, the server-rendering bundle (undecided,
   `D-272`), tests or development packages. A symbolic link or special
   file in the build stops it.
4. Writes `releases/cornelia-hull-art-<commit time>-<commit>.tar.gz`, its
   `.sha256` (readable by `sha256sum -c`) and a copy of its manifest. The
   archive is the same byte for byte each time the same commit is built
   with the same tools.
5. Inspects the archive, then unpacks it into another new folder and
   builds Laravel's configuration, route, event and view caches there with
   throwaway storage: the smoke check (`--no-smoke` skips it).

## What `inspect` checks

Without unpacking or running anything, so it is safe on any archive:

- a gzip-compressed POSIX ustar archive of folders and regular files
  only: no links, devices or extended headers; no absolute, `..` or
  otherwise unsafe paths; modes 0755 and 0644 only; each folder before
  its contents; no path twice; nothing after the end marker; size limits;
- the manifest first, strict in its fields, and every other entry exactly
  as it lists them (type, mode, size, SHA-256): nothing added, missing or
  changed;
- the package policy, the migrations and `composer.lock` as the manifest
  records them, and no development packages;
- the archive's SHA-256: against `--sha256` from a record you trust, or
  else against the `.sha256` file beside it (which proves only that the
  two agree).

## Layout

| Folder          | Holds                                                                                                     | Depends on                              |
| --------------- | --------------------------------------------------------------------------------------------------------- | --------------------------------------- |
| `src/Core`      | Paths, entries, the tar writer and reader, the manifest, extraction                                       | PHP only                                |
| `src/Artifact`  | This site's package policy, the packager, the inspector, the builder                                      | Core; the builder also Symfony Process  |
| `src/Backup`    | Encrypted, streamed backup sets                                                                           | Core; PHP's `sodium`                    |
| `src/Plan`      | Migration reviews, the planner and the plan it records                                                    | Core                                    |
| `src/Operation` | The deployment lock, the journal, the recovery assessment                                                 | PHP only                                |
| `src/Remote`    | What runs on the target: status, preflight, install, settings, deploy, rollback, recover, resolve, backup | Core, Host, Operation, Backup; PHP only |
| `src/Helper`    | Builds the host-side helper from the parts above                                                          | PHP only                                |
| `src/Transport` | Running commands and moving files: OpenSSH, or this machine                                               | Symfony Process                         |
| `src/Deploy`    | A target's settings and the local side of an operation                                                    | Transport, Helper                       |
| `src/Console`   | The commands                                                                                              | Symfony Console                         |

`Core` and `Operation` use nothing but PHP, so that the small helper uploaded to the
host for each operation can carry the same reader and checks.

## Planning a deployment

`plan` inspects the release to deploy, reads the migrations of the one
the target runs (its archive or its `.manifest.json`) and the reviews the
new release carries in `database/migration-reviews.json`, and writes a
plan to `releases/plans/`. Each migration a release adds needs a review
there for its exact SHA-256, saying whether the release before it still
works with the database once it has run (`previous_release_compatible`).

| Rollback class | When                                                                       | The plan                                        |
| -------------- | -------------------------------------------------------------------------- | ----------------------------------------------- |
| `none`         | The same migrations, byte for byte                                         | Deployable                                      |
| `compatible`   | Only added migrations, each reviewed as compatible                         | Deployable; backup first                        |
| `incompatible` | An added migration reviewed as not compatible                              | Needs the owner's acknowledgement; backup first |
| `uncertain`    | Unreviewed, reviewed for other bytes, or a deployed one changed or removed | Refused (exit 1)                                |

The plan records the release and the migrations the target must be found
with; `deploy` checks both on the target before it changes anything.

## The lock, the journal and recovery

`src/Operation` holds what the host-side helper will use. The lock is an
exclusive `flock` taken without waiting; whoever holds it is named in the
file, and it is freed when its process ends. The journal is one JSON
record per line, written and synced to disk before the step it describes
(`intent`) and after (`done` or `failed`); a last line cut short is read
as not knowing. A deploy's steps are prepare, gate, backup, migrate,
activate, check and reopen. `recover --journal` reads a journal and says
what is safe, changing nothing:

| Verdict                    | Means                                                                           |
| -------------------------- | ------------------------------------------------------------------------------- |
| `clean`, `nothing-changed` | Nothing to do (exit 0)                                                          |
| `safe-to-reopen`           | Writes paused, the database untouched                                           |
| `uncertain-database`       | A migration began and did not finish, or failed: stay paused; the owner decides |
| `resume-activation`        | Migrated but not switched: stay paused, continue the deploy                     |
| `reconcile-activation`     | The switch's end is unknown: read which release is current first                |
| `resume-checks`            | Switched but not checked                                                        |
| `unknown`                  | The journal is torn or damaged: stay paused; the owner decides                  |

## The host side

`src/Host` and `host/` follow what the hosting experiments established
(`D-285`, [hosting verification](../../docs/hosting-verification.md#observed-on-the-account-11-december-2026)).
They use only PHP, and processes go through `proc_open` by PHP's full
path. Nothing here has run on the host yet; `tests/Host` exercises it
against a fake target behind PHP's built-in web server.

- **`host/front-controller.php`** becomes the website folder's `index.php`,
  installed once and never replaced. It reads the private `current`
  pointer on every request and runs that release with the shared storage.
  While the gate is closed it serves the site's own 503 without starting
  the application. Every request holds a shared lock on the gate for as
  long as it runs, and one that cannot take it at once is answered 503.
- **`Pointer`** names the active release and is replaced by rename.
  **`Activator`** prepares a release (the target's `.env` copied in at
  every activation, then `artisan optimize`), publishes its public files
  (hashed assets added and never removed, fixed files replaced one by
  one, the front controller never touched) and switches the pointer.
  The folder's `.htaccess` keeps the target's own lines (staging's password
  and the address let through for Stripe's messages) above a marker line;
  a deploy replaces only the release's rules below it, and refuses a file
  without the marker.
- **`Gate`** closes with Laravel's own `artisan down --render=errors::503`
  in the shared storage, so it stays closed if a deploy dies. It drains by
  taking the gate lock exclusively, which waits for running requests and
  cron runs up to a limit, then opens with `artisan up`.
- **`host/cron.php`** is the one hPanel cron entry, every minute. It runs
  one at a time under its own lock, skips while the gate is closed or a
  drain is under way, and runs `schedule:run` and then the queue for
  about 50 seconds, for the release the pointer names.

## Reaching a target

- **Its settings** are a JSON file, `targets/<name>.json`: the target's
  name (`staging` or `production`, which plans, its settings' `SITE_TARGET`
  and its database's mark must all say; asked for by name, the file must
  carry that name), its private folder, its website folder, PHP by its
  full path, and how to reach it. The folders are plain absolute paths,
  never one inside the other, and the private folder never inside a
  `public_html`: refused here before anything reaches the host, and by the
  helper again. They name the account's user, host and paths, so
  everything in `targets/` is ignored by git except the examples and the
  rehearsal's own (`targets/.gitignore`); `targets/staging.example.json`
  shows the shape.
- **SSH** (`src/Transport/Ssh.php`) uses the OpenSSH client with the
  host's key pinned in the file the target names (for staging,
  `targets/staging.known_hosts`, ignored by git), strict checking, no
  prompts and nothing learned on the way. With no key for the host, the
  tool refuses before connecting. A key goes in only once its fingerprint
  is checked with the owner ([staging-install.md](../../docs/staging-install.md),
  section 4). With no `identity` in the target file, the key comes from
  the operator's SSH agent. Files go through ssh itself (`cat` into a
  partial file, then `mv`). The dev image has no SSH client: the
  operator's container does (`make release-remote`, below).
- **The helper** (`src/Helper/Bundler.php`) is one PHP file with no
  dependencies, built from `Core`, `Host`, `Operation`, `Backup`, `Remote`
  and the inspector, the same byte for byte from the same sources. Each
  operation sends it to the target's `incoming/` under its own name and
  runs it by PHP's full path, naming the SHA-256 the local side built: the
  helper's first act is to hash itself and refuse to run on a mismatch, so
  a copy cut short or changed in transit never runs. It is removed when
  the operation ends. `install --check` sends it instead to a new private
  folder in the account's home (`~/.release-check.*`), removed afterwards,
  so that the preflight writes nothing in the target's folders.
  `release helper FILE` writes it out to read.
- **Files sent** (archives, the settings) are checked on the target by
  their SHA-256 before use, and the archive is inspected there again in
  full before it is unpacked. What was sent is discarded when the command
  ends, whatever happened; the settings for `install --check` travel on
  the helper's standard input and are never written on the target.

## Operations on a target

Every operation that changes something takes the deployment lock, refuses
to start while the journal's last operation is unfinished, and journals
each step. Under the lock it first removes what interrupted operations
left: settings copies and uploads cut short in `incoming/`, a backup's
working folder (which may hold a plaintext dump), a release folder being
unpacked (`releases/.partial-*`) and an unfinished backup set; `status`
lists them meanwhile. Rollback, backup and settings refuse a target whose
settings or database mark are another target's, as deploy does.

| Operation            | Does                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         | Refuses, changing nothing                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `status`             | Installed or not; active and kept releases; gate; lock holder; the last journal records and recovery's verdict; settings' `SITE_TARGET` (the only value of the settings it reports); the database's mark and migrations run; the recovery key's fingerprint; backups, and unfinished sets apart; leftovers of interrupted operations; whether `shared/.env.previous` exists; the dump client and its version; disk; PHP                                                                                                                                                                                                                                                                                                                                      | Nothing to refuse                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| `install --check`    | Reports, changing nothing, every refusal `install` would make, findings for the owner (the dump client missing, little disk, a password file inside the website folder), and the facts: PHP's version, extensions and disabled functions, the database (reachable, server version, tables), the private and website folders, the `.htaccess` (marker, `AuthType`, `AuthUserFile`, `Require valid-user`), the dump client, disk. Exits 0 only when nothing would stop an installation                                                                                                                                                                                                                                                                         | Nothing to refuse                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| `install`            | Checks first, then again under the lock; only the lock and journal folders exist before it is held. prepare: the private layout and modes (0711 on the route to the public media, 0700 and 0600 elsewhere), the settings at `shared/.env` (0600), the recovery public key, unpack, caches, and `site:check-target`, letting through only the faults an empty database necessarily gives. migrate: every migration, then `site:mark-target`. check: the checks, before anything is served. activate: the front controller, the cron wrapper, the storage link (with `ln`: PHP's `symlink()` is disabled on the host), the public files, the pointer. Prints the one cron entry for hPanel. An installation that failed before migrating is run again as it is | A private folder not empty (beyond what an installation that stopped before migrating left), a website folder missing or holding `index.php`, `storage` or `build`, a website folder not of `APP_URL`'s host (`…/domains/<host>/public_html`), on staging a `.htaccess` without the password (`AuthType` and `Require valid-user` above the marker), a database unreachable or with tables, settings not naming this target or without `APP_KEY`, PHP below 8.4 or lacking an extension the helper or the release needs, `proc_open` disabled; then any `site:check-target` fault an empty database does not explain |
| `settings`           | prepare (the file in use kept as `shared/.env.previous`, 0600), gate (close, drain), activate (the new file in place, copied into the active release, caches rebuilt), check, reopen. If the checks fail, the previous settings go back, caches are rebuilt, the checks run again, and the site reopens on them. Prints only the names that changed                                                                                                                                                                                                                                                                                                                                                                                                          | Another `SITE_TARGET`, another or no `APP_KEY`, an `APP_URL` not of the website folder's host; the settings or mark of another target; the gate closed (except after a settings change whose checks failed)                                                                                                                                                                                                                                                                                                                                                                                                          |
| `plan --from-target` | Reads the active release and its manifest from the target, and its migration ledger, which must hold all that release's migrations. A database ahead after a rollback is planned as already run                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              | A database missing migrations, or holding ones neither release carries                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `deploy`             | prepare, gate (close, then wait up to 150 s for requests and cron runs in flight), backup (when migrating; a failure reopens the old release), migrate, activate (publish, switch), check, reopen. Keeps the plan on the target for later rollbacks                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          | The plan for another target; settings or the database's mark not this target's; the active release itself; another active release or other migrations than the plan expected; another archive (SHA-256); an uncertain plan; an incompatible one without `--acknowledge-incompatible`; the gate already closed; lines below the `.htaccess` marker that are no kept release's rules                                                                                                                                                                                                                                   |
| `rollback --to`      | The same steps without backup or migrate, to a release still unpacked. Also the way back from a deploy whose checks keep failing (recovery says resume-checks): it goes back with the gate still closed                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      | Migrations run since that are not reviewed as compatible in a kept plan, or reviewed against a later release than the one gone back to (one deploy at a time: a review vouches only for the release its deploy started from); lines below the `.htaccess` marker; the settings or mark of another target                                                                                                                                                                                                                                                                                                             |
| `recover --apply`    | Removes what interrupted operations left; reopens a paused site whose database was not touched; copies the settings in again, rebuilds the caches and runs the checks of a release switched but not checked, reopening only if they pass; settles a switch whose end is unknown by reading the pointer                                                                                                                                                                                                                                                                                                                                                                                                                                                       | Never reopens after a migration that began and did not finish, a database ahead of its release, or a damaged journal                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| `recover --resolve`  | The owner's decision on uncertain-database, resume-activation, unknown, an off-plan reconcile-activation or resume-checks: `--resolve=<that verdict> --serve=<release>` asserts that the database is fit for that release. The assertion is written in words in the journal (naming any migrations the database ran that the release does not carry), then the release is prepared, writes paused if they were not, published, made current and checked; writes reopen only if the checks pass. A journal that cannot be read is kept aside. The database is never touched                                                                                                                                                                                   | A verdict that is not the journal's; a release not unpacked, or whose migrations the database has not all run; the settings or mark of another target; lines below the `.htaccess` marker                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `backup`             | Gate, drain, dump (`mariadb-dump`, else `mysqldump`, by its full path, in one transaction, its password in a 0600 file, never on its command line; every write checked, the dump read back through and required to end with the client's "Dump completed" line), seal with the media to the recovery key beside the set's place, check, rename into place, reopen whether or not it worked. `--pull` copies the set here and checks it without the key                                                                                                                                                                                                                                                                                                       | No active release, or the gate closed; the settings or mark of another target                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |

The checks before reopening: the application's own `site:check-target`
(settings, mark, mail and Stripe rules for the target), every migration
the release carries recorded as run, and its configuration cache built.

The database is reached with its own connection for each question (the
host closes one idle for 20 seconds) and the same short, jittered retry
of the host's refusal of new connections as the application (`D-286`).
The connection-retry settings stay configuration: a target's settings may
set `DB_CONNECT_RETRY_MS` (the rehearsal's do; 0 turns it off), and a
target without the host's limit is never slowed, as the retry acts only
on that refusal.

## Operating a target

From the operator's machine, `make release-remote ARGS="…"` runs the tool
in a small container (`containers/operator`: PHP 8.4 on the command line
and an SSH client) with the repository at `/app`. Building and inspecting
archives stay in the dev stack (`make release`).

- **The SSH agent.** `SSH_AUTH_SOCK` must be a socket and `ssh-add -l`
  must list a key, or it refuses to start. The socket is mounted into the
  container; no key is ever copied.
- **The settings**, when a command needs them: `RELEASE_SETTINGS=stg`
  downloads that Doppler config (`doppler secrets download --project
  cornelia-hull-art --config stg --format env --no-file`) into a new 0700
  folder under `$XDG_RUNTIME_DIR` (else `mktemp -d`), as a 0600 file,
  mounts the folder read-only at `/settings`, and removes it on exit
  whatever happens. The file is `/settings/settings.env`. No value is ever
  on a command line or in the container's environment.
- `RECOVERY_DIR=<folder>` is mounted at `/recovery` (the recovery private
  key: `backup:keygen` writes it there and never over an existing file),
  `BACKUPS_DIR=<folder>` at `/backups` (pulled sets and restores).

With the staging target file and its pinned key in place
([staging-install.md](../../docs/staging-install.md), section 4):

```sh
# The release, in the dev stack; note the SHA-256 it prints.
make release ARGS="build"
make release ARGS="inspect releases/cornelia-hull-art-<name>.tar.gz"

# The recovery key pair, once, outside the repository (the private key stays with the owner).
RECOVERY_DIR=~/cornelia-recovery make release-remote ARGS="backup:keygen /recovery/staging.key"

# Preflight: changes nothing.
RELEASE_SETTINGS=stg make release-remote ARGS="install staging releases/cornelia-hull-art-<name>.tar.gz --check --env-file=/settings/settings.env"

# Installation; then add the cron entry it prints in hPanel.
RELEASE_SETTINGS=stg make release-remote ARGS="install staging releases/cornelia-hull-art-<name>.tar.gz --sha256=<sha256> --env-file=/settings/settings.env --recovery-public-key=<public key>"

# Settings changed in Doppler (Stripe's test keys, say).
RELEASE_SETTINGS=stg make release-remote ARGS="settings staging --env-file=/settings/settings.env"

make release-remote ARGS="status staging"

# A deploy: plan against what the target runs, then carry it out.
make release-remote ARGS="plan releases/cornelia-hull-art-<new>.tar.gz --from-target=staging --out=releases/plans/<new>.staging.plan.json"
make release-remote ARGS="deploy staging releases/cornelia-hull-art-<new>.tar.gz --plan=releases/plans/<new>.staging.plan.json"

make release-remote ARGS="rollback staging --to=<release name>"

# A backup set, copied here and checked without the key; then with it, and restored into a new folder.
BACKUPS_DIR=~/cornelia-backups/staging make release-remote ARGS="backup staging --pull=/backups"
BACKUPS_DIR=~/cornelia-backups/staging RECOVERY_DIR=~/cornelia-recovery make release-remote ARGS="backup:verify /backups/<set id> --key=/recovery/staging.key"
BACKUPS_DIR=~/cornelia-backups/staging RECOVERY_DIR=~/cornelia-recovery make release-remote ARGS="backup:verify /backups/<set id> --key=/recovery/staging.key --restore-to=/backups/restored-<set id>"

# After an interruption: what is safe; then finish what needs no judgement; or the owner's decision.
make release-remote ARGS="recover staging"
make release-remote ARGS="recover staging --apply"
make release-remote ARGS="recover staging --resolve=<verdict> --serve=<release name>"
```

The public key is the `public:` line of the key file (`sed -n 's/^public:
//p' ~/cornelia-recovery/staging.key`); it is not a secret. Paths with
spaces are not supported in `ARGS` or the mounted folders.

### A first installation that stopped

An installation that failed before migrating (a setting refused by
`site:check-target`, the archive refused, a lost connection while
unpacking) changed nothing the website or the database uses: fix the
cause and run `install` again as it was. Past that point it is reset by
hand, with the owner, before installing again:

1. `status` shows where it stopped (the journal's last records).
2. If it stopped after `migrate` began: empty staging's database in hPanel
   (drop every table; never another database).
3. If `activate` began: in the website folder remove `index.php`, the
   `storage` link and `build/`, and in its `.htaccess` keep only the lines
   above the release marker (remove the marker and everything below it).
   The host's placeholder and the owner's lines stay.
4. Remove the private folder (`~/apps/staging`).
5. `install --check` must then say that nothing would stop an
   installation.

## The rehearsal

`make release-rehearsal` builds a disposable target from
`containers/rehearsal` (its own compose project, network and volume) and
runs `containers/rehearsal/rehearse.sh`: the tool in an operator
container, over SSH with a pinned key, against a target shaped like the
account: user `u100`, PHP 8.4 at `/opt/alt/php84/usr/bin/php` with the
host's disabled functions, Apache reading the same `.htaccess`, the
website folder made beforehand with a placeholder, a cron-like runner
(every 20 seconds here) and MariaDB 12.3.4 with `wait_timeout` 20 and
READ COMMITTED. The releases are real archives of this repository: A is
the commit checked out; B and C add a reviewed migration (C's fails part
way), made as git objects only, never on a branch. The target's settings
are staging's as the owner wants them: the shop off and no Stripe
setting. The website folder gets the owner's password protection (Apache
basic authentication, its password file outside the folder) before the
installation, as on staging.

The cases: a wrong or unpinned host key; the preflight (refusing staging
without its password, then ready and changing nothing; after the
installation, saying why not); a first installation with a faulty
setting refused before migrating and then run again; cron; an unpacking
killed part way, then deploy B; refusals that change nothing (lines
below the `.htaccess` marker among them); requests in flight and two
operations at once; rollback and forward again, the owner's lines kept
throughout; settings changed, an `APP_KEY` change refused, a failing
change put back; a helper killed with writes paused; a failed backup; a
backup pulled, checked and restored elsewhere; a migration that fails
part way, then resolved by the owner (`recover --resolve`); and the
operator's path (`containers/operator/run.sh` and `make release-remote`)
with a throwaway SSH agent holding the rehearsal's key and a stand-in for
`doppler`. `make release-rehearsal-down` discards it all.

What it cannot show: LiteSpeed itself, the web server running as a user
other than PHP's, CageFS, the host's process and connection limits, and
Hostinger's own cron. Those come from the staging installation.

## Backups

Encrypted, verifiable backup sets of a target's database dump and media.
`release backup <target>` makes one on the target with writes paused
(above); these commands seal a dump file and a media folder given to them,
and check and restore sets anywhere.

```sh
make release ARGS="backup:keygen ~/recovery/cornelia-backup.key"   # once, on the owner's machine
make release ARGS="backup:seal SET --public-key=… --database=dump.sql.gz --media=storage/app --release-manifest=….manifest.json"
make release ARGS="backup:verify SET"                                # anywhere, no key: did the copy arrive intact?
make release ARGS="backup:verify SET --key=recovery.key"             # decrypt and check every byte, write nothing
make release ARGS="backup:verify SET --key=recovery.key --restore-to=NEW_FOLDER"
```

- **Keys.** `backup:keygen` makes an X25519 key pair (libsodium) and
  writes it to a new file of mode 0600. Only the public key goes to a
  target. The private key stays off every host and out of the
  application's secrets; keep a second copy wherever you keep recovery
  material. **Without it, no backup can be restored.**
- **Encryption.** Each set has its own random key, which encrypts each
  member with libsodium's secretstream (XChaCha20-Poly1305) in 64 KiB
  chunks, and is itself sealed (`crypto_box_seal`) to the public key. A
  target can make a set but never read one. Each chunk is authenticated
  together with the set's id and the member's name, so a changed, dropped,
  repeated or moved chunk, a file cut short, or a member taken from
  another set does not decrypt. Memory stays the same whatever the size:
  a 200 MiB photograph was sealed and verified with 0.3 MiB above the
  baseline.
- **A set** is a new folder of mode 0700: `set.json`, `contents.enc`,
  `database.enc` and `media.enc` (the media folder as one uncompressed
  ustar archive, streamed into the encryption; never written out in
  plaintext). `set.json` is written last, so a set without it is
  unfinished.
- **What is plaintext, and why.** `set.json` holds only what is needed
  before the key is at hand and reveals nothing private: the set's id and
  capture time, the key's fingerprint (SHA-256 of the public key) and the
  sealed set key, the release and its migration inventory (public in the
  repository, and what a rollback decision needs), and each encrypted
  file's size and SHA-256 for checking a copy. Everything about the
  contents is encrypted in `contents.enc`: each member's plaintext size
  and SHA-256, the dump's file name and the media's file count. With the
  key, `set.json`'s fields are compared with their encrypted copies, so
  editing it is caught; without the key it is not, and there is no
  signature.
- **Media** is archived with modes 0644 (0755 if executable) for files and
  0755 for folders, and the capture time as every file's time; the
  database holds the times that matter. A link or special file in the
  media stops the backup instead of being skipped.
- **Restore** checks the whole set first, then writes into a folder that
  must not exist: the dump under its original name with mode 0600, and the
  media under `media/`, validated in full before anything is unpacked. It
  loads nothing into a database. If anything fails, the folder is
  removed.
