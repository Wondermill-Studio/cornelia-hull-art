# Installing private staging

**Status: prepared, not performed.** The owner authorised the preparation
on 12 December 2026 ("Private Staging Installation Preparation").
Nothing here has contacted or changed the host, Doppler or any other
service. The installation itself is done together with the owner, once
he authorises it.

This is the runbook. The [staging plan](staging-plan.md) says what
staging is for, the [release tool's README](../tools/release/README.md)
how the tool works, and [hosting verification](hosting-verification.md)
what is known about the account.

## 1. How staging is configured

What the owner asked for, and what holds each in place:

| Owner's requirement                                    | How it is met                                                                                                                                                                                                                                                               | Enforced by                                                                                   |
| ------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| Shop off                                               | A new database starts with the shop off (`site.defaults.shop_enabled`)                                                                                                                                                                                                      | The Studio refuses to turn it on without a payment gateway (`ShopReadiness`)                  |
| Stripe unconfigured                                    | No `STRIPE_*`, no `SHOP_GATEWAY` in the settings                                                                                                                                                                                                                            | `site:check-target` passes only "no gateway and the shop off" (`15eba40`)                     |
| No payment can be started                              | Without a key the site falls back to the fake gateway, which production refuses; the cart and quote sending are closed while the shop is off                                                                                                                                | `Gateways`; acceptance check C4                                                               |
| Secure session cookies                                 | `SESSION_SECURE_COOKIE=true`                                                                                                                                                                                                                                                | The application refuses to start in production without it (`SecurityConfiguration`)           |
| No server rendering, no debug                          | `INERTIA_SSR_ENABLED=false`, `APP_DEBUG=false`                                                                                                                                                                                                                              | `site:check-target` (and the start-up check for debug)                                        |
| Kept out of search engines; open for now               | No host password for now (the owner's decision, 12 December: easy review; reconsidered before real catalog content is loaded); `SITE_ALLOW_INDEXING=false` (crawlers turned away, no sitemap, `noindex`). The Studio's own sign-in and second step guard everything private | `site:check-target` for indexing; the preflight reports the missing password; checks B1 to B3 |
| CDN stays off                                          | Hostinger's CDN is off for staging (hosting verification, row 23); no trusted proxies are set, so the visitor's own address is used                                                                                                                                         | hPanel; check B5                                                                              |
| Mail only to named people                              | `MAIL_ONLY_TO` lists the owner's and Cornelia's addresses                                                                                                                                                                                                                   | `site:check-target` refuses staging without it; checks J1 to J3                               |
| The host's connection limit                            | `DB_CONNECT_RETRY_MS=2000` (`D-286`); the retry acts only on the host's refusal                                                                                                                                                                                             | Configuration; check F2                                                                       |
| Its own database, storage, application key and secrets | Its own database and user, private folder and storage (`~/apps/staging/shared`), a new `APP_KEY`, the Doppler config `stg`. Production shares nothing with it but the account                                                                                               | Install refuses a database with tables; `site:mark-target` ties the database to staging       |

## 2. The settings (Doppler `stg`)

The owner creates the `stg` config in the Doppler project
`cornelia-hull-art` and fills it in (`doppler secrets set NAME=value
--config stg`). Nothing in it is ever committed, printed or put in a
command line; the tool reads it straight from Doppler into a private
temporary folder when it is needed (section 4).

| Setting                                                | Value                                                                                                                                                                                   | Note                                                                                                                                          |
| ------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `APP_NAME`                                             | `Cornelia Hull`                                                                                                                                                                         |                                                                                                                                               |
| `APP_ENV`                                              | `production`                                                                                                                                                                            | Both hosted targets run as production                                                                                                         |
| `APP_DEBUG`                                            | `false`                                                                                                                                                                                 |                                                                                                                                               |
| `APP_KEY`                                              | A new key for staging alone                                                                                                                                                             | Made once, never reused from `dev` or for production. Changing it later is refused by the tool (it would end every session and stored secret) |
| `APP_URL`                                              | `https://staging.corneliahull.com`                                                                                                                                                      | `site:check-target` requires exactly this                                                                                                     |
| `SITE_TARGET`                                          | `staging`                                                                                                                                                                               |                                                                                                                                               |
| `SITE_ALLOW_INDEXING`                                  | `false`                                                                                                                                                                                 |                                                                                                                                               |
| `INERTIA_SSR_ENABLED`                                  | `false`                                                                                                                                                                                 | `D-282`                                                                                                                                       |
| `LOG_CHANNEL`, `LOG_DAILY_DAYS`                        | `daily`, `14`                                                                                                                                                                           | Logs kept two weeks, in the private storage                                                                                                   |
| `DB_CONNECTION`                                        | `mariadb`                                                                                                                                                                               |                                                                                                                                               |
| `DB_HOST`, `DB_PORT`                                   | `localhost` and `3306`. Not the server's name or address: the database user may sign in from `localhost` only, and the server's own address counts as remote (seen at the installation) |                                                                                                                                               |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`            | Staging's own database and user, made in hPanel                                                                                                                                         | Not the main site's                                                                                                                           |
| `DB_CONNECT_RETRY_MS`                                  | `2000`                                                                                                                                                                                  | The host's limit (`D-286`); leave the base and maximum waits at their defaults                                                                |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION`    | `database`                                                                                                                                                                              | The defaults; listed so nothing else is assumed                                                                                               |
| `SESSION_SECURE_COOKIE`                                | `true`                                                                                                                                                                                  |                                                                                                                                               |
| `MAIL_MAILER`, `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT` | `smtp`, `smtps`, the host's SMTP server as hPanel shows it, `465`                                                                                                                       | Ports 465 and 587 are open; 25 is not                                                                                                         |
| `MAIL_USERNAME`, `MAIL_PASSWORD`                       | The sending mailbox's                                                                                                                                                                   |                                                                                                                                               |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`                  | That mailbox's address on the site's domain; `Cornelia Hull`                                                                                                                            | `site:check-mail` refuses example addresses                                                                                                   |
| `MAIL_ONLY_TO`                                         | The owner's and Cornelia's addresses, comma-separated                                                                                                                                   | Staging writes to nobody else (staging plan §4)                                                                                               |
| **Not set**                                            | `STRIPE_*`, `SHOP_GATEWAY`, `SHOP_FAKE_GATEWAY_SECRET`, any proxy or CDN setting, `AWS_*`, `REDIS_*`                                                                                    | Stripe's test keys come later, through the tool's `settings` operation (section 6)                                                            |

## 3. What the owner does in hPanel before the installation

Each is the owner's, in hPanel; none is done by the tool.

1. **The staging website** exists with its own folder,
   `~/domains/staging.corneliahull.com/public_html`, its certificate, and
   HTTP sent to HTTPS (all observed on 11 December). Leave Hostinger's
   placeholder page; the tool keeps it.
2. **PHP 8.4** for that website, with `sodium` loaded for the web as well
   as the command line (only the command line was checked).
3. **CDN off** for staging (it is).
4. **A database and user for staging only**, with a long generated
   password, put straight into Doppler `stg`.
5. **No password protection for now** (the owner's decision, 12
   December). If it is added later ("Password Protect Directories"), it
   writes its lines to the folder's `.htaccess`; the tool adds its own
   rules below a marker line and keeps everything above it at every
   deploy, and refuses to deploy over lines that end up below it.
6. **A mailbox** to send from, on the site's domain, its password put
   into Doppler `stg`.
7. **After the installation:** the one cron entry the tool prints, every
   minute (section 5, step 7).

## 4. The operator's machine

The tool runs on the owner's machine (WSL), in a small container with
PHP 8.4 and an SSH client (`make release-remote`). His keys never enter a
container or the repository: the container uses his running SSH agent
through its socket.

1. **SSH agent.** In the shell that runs the tool, the agent must be
   running with the key the host accepts: `ssh-add -l` lists it. The
   wrapper refuses to start otherwise.
2. **The host's key, pinned.** The hosting investigation connected with
   a key the owner accepted. On the machine that made that connection:

    ```sh
    ssh-keygen -l -F '[HOST]:65002'      # the fingerprint accepted then
    ssh-keygen -F '[HOST]:65002' | grep -v '^#' > tools/release/targets/staging.known_hosts
    ssh-keygen -H -f tools/release/targets/staging.known_hosts && rm tools/release/targets/staging.known_hosts.old
    ```

    (`HOST` is the account's SSH host from hPanel; if that connection was
    made from Windows, the file is `%USERPROFILE%\.ssh\known_hosts`.) At
    the installation, the first contact compares: `ssh-keyscan -p 65002
    -t ed25519 HOST | ssh-keygen -lf -` must show the same fingerprint as
    above, or everything stops. The tool connects only with strict
    checking against that one file, and learns nothing on the way.

3. **The target file**, `tools/release/targets/staging.json`, copied
   from `staging.example.json` with the account's user and host filled
   in. It and the pinned key are ignored by git (`targets/.gitignore`)
   and are never committed.
4. **The recovery key pair**, made once, outside the repository (section
   5, step 2). Only its public half goes to the host. The private key is
   kept by the owner with his recovery material; without it no backup
   can be restored.
5. **Doppler `stg`** filled in (section 2).

## 5. Installing

Run from the repository on the owner's machine, in the shell where the
SSH agent holds his key. `make release` runs in the dev stack (`make up`
first; through `doppler run --` as usual); `make release-remote` runs the
tool in the operator container with his agent (the [README](../tools/release/README.md#operating-a-target)
says exactly what it mounts). `<name>` is the release's name as `build`
prints it.

1. **The release.** The owner chooses the commit (staging plan §9); it
   must have passed CI.

    ```sh
    make release ARGS="build <commit>"
    make release ARGS="inspect releases/cornelia-hull-art-<name>.tar.gz"
    ```

    Note the SHA-256 `build` prints.

2. **The recovery key pair**, once, into a folder outside the repository
   that the owner keeps (and copies to wherever he keeps recovery
   material):

    ```sh
    mkdir -p ~/cornelia-recovery && chmod 700 ~/cornelia-recovery
    RECOVERY_DIR=~/cornelia-recovery make release-remote ARGS="backup:keygen /recovery/staging.key"
    sed -n 's/^public: //p' ~/cornelia-recovery/staging.key     # the public key, for step 5
    ```

3. **The first contact: the host's key.** With the owner's approval for
   contacting the host:

    ```sh
    ssh-keyscan -p 65002 -t ed25519 HOST | ssh-keygen -lf -
    ```

    It must show the fingerprint pinned in section 4. If it does not,
    stop: nothing else is run.

4. **Preflight: the target's identity, and nothing changed.**

    ```sh
    RELEASE_SETTINGS=stg make release-remote ARGS="install staging releases/cornelia-hull-art-<name>.tar.gz --check --env-file=/settings/settings.env"
    ```

    It reads, and says what would stop an installation: the target
    file's name and folders (plain, not inside each other, the website
    folder belonging to `APP_URL`'s host); an empty private folder; a
    website folder holding only the host's files and the owner's
    `.htaccess` (a missing password is reported, not refused); the settings' `SITE_TARGET`, `APP_KEY` and
    `APP_URL` (the full rules of `site:check-target` run at the start of
    the installation, before anything is migrated); the database reachable and empty; PHP 8.4 and the
    extensions the release needs; the dump client (`mariadb-dump`) and its
    version; free disk. It must end with nothing in the way. Its only
    trace on the host is its own helper copy in a temporary folder, which
    it removes.

5. **The installation.**

    ```sh
    RELEASE_SETTINGS=stg make release-remote ARGS="install staging releases/cornelia-hull-art-<name>.tar.gz --sha256=<sha256> --env-file=/settings/settings.env --recovery-public-key=<public key>"
    ```

    In order, journalled under the deployment lock: the settings are
    checked again before anything is migrated; the folders, the settings
    (`shared/.env`, 0600) and the public key; the release unpacked and
    prepared; every migration, then the database marked as staging's;
    the full checks; only then the front controller, the storage link,
    the release's rules below the owner's `.htaccess` lines, the public
    files and the switch. A refused setting changes nothing the site or
    the database uses: fix it in Doppler and run the same command again.
    Anything further along is reset by hand with the owner (README, "A
    first installation that stopped").

6. **Status**, which must be clean:

    ```sh
    make release-remote ARGS="status staging"
    ```

7. **Cron.** The installation prints one line (the host's PHP and the
   cron wrapper's path). The owner adds it in hPanel, every minute.

8. **The site's day-one data and the owner's account.** The installation
   runs the migrations only, not the seeders: the roles, categories,
   subjects and the system pages (drafts, no words) come from
   `DatabaseSeeder`, which creates no people and is safe to repeat. Over
   SSH, through the owner's `hostinger` entry, in the current release
   with the shared storage:

    ```sh
    ssh -t hostinger 'cd ~/apps/staging/releases/$(cat ~/apps/staging/current) && LARAVEL_STORAGE_PATH=$HOME/apps/staging/shared/storage /opt/alt/php84/usr/bin/php artisan db:seed --force'
    ssh -t hostinger 'cd ~/apps/staging/releases/$(cat ~/apps/staging/current) && LARAVEL_STORAGE_PATH=$HOME/apps/staging/shared/storage /opt/alt/php84/usr/bin/php artisan studio:create-owner'
    ```

    The second asks for the name, address and password (never on a
    command line).

9. **The site's starting words** (`D-292`), once a release that carries
   `SiteContentSeeder` is deployed (section 6): the home page's words,
   About, Contact, Commissions and the three policies, filled in only
   where nothing is written yet, then edited in the studio.

    ```sh
    ssh -t hostinger 'cd ~/apps/staging/releases/$(cat ~/apps/staging/current) && LARAVEL_STORAGE_PATH=$HOME/apps/staging/shared/storage /opt/alt/php84/usr/bin/php artisan db:seed --class=SiteContentSeeder --force'
    ```

    To put the package's words (`database/seeders/site-content`, `D-293`)
    over the words that are there, on staging only (it refuses on
    production, and touches no person, piece or other setting):

    ```sh
    ssh -t hostinger 'cd ~/apps/staging/releases/$(cat ~/apps/staging/current) && LARAVEL_STORAGE_PATH=$HOME/apps/staging/shared/storage /opt/alt/php84/usr/bin/php artisan db:seed --class=SiteContentReplaceSeeder --force'
    ```

    Then the acceptance of section 7.

## 6. After the installation

```sh
# A setting changed in Doppler stg (Stripe's test keys, MAIL_ONLY_TO, ...):
# the same SITE_TARGET and APP_KEY are required; checked, and put back if
# the checks fail.
RELEASE_SETTINGS=stg make release-remote ARGS="settings staging --env-file=/settings/settings.env"

# A later release: plan against what staging runs, then deploy it.
make release-remote ARGS="plan releases/cornelia-hull-art-<new>.tar.gz --from-target=staging --out=releases/plans/<new>.staging.plan.json"
make release-remote ARGS="deploy staging releases/cornelia-hull-art-<new>.tar.gz --plan=releases/plans/<new>.staging.plan.json"

# Back to the previous release, by code alone, where its migrations allow.
make release-remote ARGS="rollback staging --to=<release name>"

# A backup set, copied to the owner's machine and checked there.
mkdir -p ~/cornelia-backups/staging
BACKUPS_DIR=~/cornelia-backups/staging make release-remote ARGS="backup staging --pull=/backups"

# After an interruption: what is safe; finish what needs no judgement;
# or record the owner's own decision and serve a release.
make release-remote ARGS="recover staging"
make release-remote ARGS="recover staging --apply"
make release-remote ARGS="recover staging --resolve=<verdict> --serve=<release name>"
```

A deploy closes the site (its own 503) while it backs up, migrates and
switches, and reopens only once the checks pass. A deploy that migrates
always takes a verified backup first; if the backup fails, the old
release reopens untouched. Hostinger's password protection, if added
later, and any change to it, must stay above the release marker in the website folder's
`.htaccess`: the tool refuses to deploy or roll back over lines below
it.

## 7. Hosted acceptance

In order; each result is written into
[hosting verification](hosting-verification.md) under "Observed". Stop at
any failure.

**A. Installation**

- A1. Preflight (`install --check`) on the empty target: the target's
  identity, an empty private folder, a website folder with only the
  host's files and the owner's `.htaccess`, an empty database, PHP 8.4
  and its extensions, the dump client, disk.
- A2. Installation: migrated, marked as staging, serving; the
  placeholder and the owner's `.htaccess` lines kept; `status` clean.
- A3. A second `install` is refused.

**B. HTTPS and privacy** (no host password for now)

- B1. Signed out, nothing private answers: `/studio` sends to the
  sign-in, a private photograph's address is refused, `/up` gives
  nothing beyond its status.
- B2. `http://` is sent to `https://`; the certificate is valid.
- B3. `robots.txt` turns every crawler away; no sitemap is offered;
  pages carry `noindex`.
- B4. The Studio asks for its own sign-in and second step.
- B5. The visitor's own address reaches the application (two sign-in
  attempts from two connections are counted apart; hosting row 23).
- B6. Nothing private answers through the website folder: the private
  folder's files, `.env`, logs and backups have no address.

**C. Public pages and the Studio**

- C1. The owner's account is made with the one-time command; he signs in
  and sets up his second step (staging plan §6).
- C2. Home, gallery, a piece, made to order, a page: themed, with
  fonts and assets.
- C3. The Studio opens; a piece is added, published and seen on the
  public site; unpublished, and gone from it.
- C4. The shop is off and cannot be turned on (the Studio says why); no
  cart, and no quote can be sent for payment; `site:check-target` says
  "Payments: none can be taken".

**D. Assets and photographs**

- D1. Built assets load, with no console errors; the caching headers
  the host gives them are written down (the site sets none of its own
  for static files).
- D2. Public photographs are served as files, without PHP.
- D3. Private photographs are served to the signed-in Studio only, as
  measured in [database connections](plans/database-connections.md).

**E. Uploads and processing**

- E1. A 25 MB photograph and a 60-megapixel synthetic sample are
  uploaded; their sizes are made by the queue within the limits.
- E2. The untouched original is in the private storage with no public
  address.

**F. The database connection limit**

- F1. The artwork list with 30 or more pieces: a cold view, then a fast
  scroll to the bottom, on a desktop and a phone. No error; the log shows
  whether the retry acted (one warning per connection that needed it).
- F2. Two people at once (the owner and a second browser) scrolling and
  saving. No refusal reaches a page.
- F3. A photo job longer than 20 seconds finishes (the idle timeout).

**G. Cron, schedule and queue**

- G1. The cron entry fires each minute; `schedule:run` and the queue
  run for the active release; no two runs overlap.
- G2. A run that makes photograph sizes finishes inside the host's
  limits.

**H. A second release and a rollback**

- H1. `plan --from-target`, then `deploy` of a later commit: gated,
  backed up if it migrates, switched, checked, reopened; the owner's
  `.htaccess` lines kept.
- H2. A compatible rollback to the first release, then forward again.

**I. Backups**

- I1. `backup`, then `backup --pull`: the set is copied to the owner's
  machine and verifies without the key.
- I2. With the key, restored into a disposable database and folder on
  the owner's machine: the pieces, the owner's account, a photograph byte
  for byte. Nothing restored touches staging or the dev database.

**J. Mail, to listed addresses only**

- J1. `site:check-mail` and `site:check-target` find nothing wrong.
- J2. An invitation and a password reset arrive at a listed address.
- J3. An invitation to an unlisted address is not sent; the Studio says
  so; the log says so without the address.

**Later, as separate staging work:** Stripe in test mode (staging plan
§8a), after the owner adds its test keys with the `settings` operation;
and AU-15.

## 8. Manual procedures until they are automated

Pruning, backup retention and a restore-drill command are not built; the
owner agreed they need not delay staging. Until they are, by hand, only
while `status` shows no operation running:

- **Old releases.** Each is about 10,400 files, and the account has a
  file-count limit. `status` names the current release and the ones kept.
  Keep the current one and the one before it (the rollback target);
  remove older ones over SSH: `rm -rf ~/apps/staging/releases/<old
  name>`. Never the current one, never one a kept plan would roll back
  to. Leftovers of an interrupted unpack (`releases/.partial-*`) are
  removed by the tool itself.
- **Backup sets on the host** (`~/apps/staging/shared/backups/<set id>`).
  Once a set is pulled and verified with the key on the owner's machine,
  remove the older sets on the host, keeping the latest two.
- **A restore drill**, into a disposable database on the owner's
  machine, never staging's or the dev database:

    ```sh
    BACKUPS_DIR=~/cornelia-backups/staging RECOVERY_DIR=~/cornelia-recovery make release-remote ARGS="backup:verify /backups/<set id> --key=/recovery/staging.key --restore-to=/backups/restored-<set id>"
    make hostdb-up                      # an empty MariaDB 12.3, in memory
    doppler run -- podman compose exec -T hostdb mariadb -uroot -phostdb-root -P3307 -h127.0.0.1 -e 'CREATE DATABASE restore_drill'
    gunzip -c ~/cornelia-backups/staging/restored-<set id>/<dump file> | doppler run -- podman compose exec -T hostdb mariadb -uroot -phostdb-root -P3307 -h127.0.0.1 restore_drill
    doppler run -- podman compose exec -T hostdb mariadb -uroot -phostdb-root -P3307 -h127.0.0.1 restore_drill -e 'SELECT COUNT(*) FROM artworks; SELECT COUNT(*) FROM users; SELECT COUNT(*) FROM photographs'
    make hostdb-down                    # discards it
    ```

    The counts must match what staging held; a photograph under
    `restored-<set id>/media/` must match its original byte for byte
    (`sha256sum`). The `hostdb` passwords are the disposable container's
    own, not secrets. (The rehearsal restored a set into a fresh
    database the same way; these exact commands have not been run
    against a real staging set.)

## 9. Before the installation: what is still needed

**No code blocker remains.** The focused review's blocker (an
installation went live before its checks) and its other findings are
fixed and rehearsed (31 rehearsal cases, `254878e`).

What the owner provides or does:

1. Approval to contact the host and install.
2. The host's key pinned and compared (section 4, step 2; section 5,
   step 3).
3. `tools/release/targets/staging.json` from the example.
4. Doppler `stg` created and filled in (section 2).
5. In hPanel: staging's database and user and the sending mailbox (no
   password protection for now; section 3), and afterwards the cron entry.
6. The recovery key pair, kept off the host.
7. The commit to install, and the addresses for `MAIL_ONLY_TO`.

**Believed, to be seen at the installation:** that LiteSpeed applies
the release's `.htaccess` rules as Apache did in the rehearsal; that the host has a dump client
(the preflight says); that the host's command-line PHP has every
extension the release needs (the preflight says), and the web's has
`sodium`; that `doppler secrets download` of the real `stg` config is
read as the rehearsal's stand-in was; that the owner's own agent works
through the container on WSL (a throwaway agent did).
