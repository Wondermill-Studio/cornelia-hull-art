# Hosting verification

What the site needs from the owner's Hostinger account, what Hostinger's
public documentation says, and what has actually been observed on the
account. This is work package 0 of the
[Phase 3 plan](plans/phase-3-studio-and-catalog.md) (`D-072`). It gates the
photo pipeline and the staging deployment.

**Three kinds of statement, kept apart:**

| Column         | Meaning                                                                                                                                                                       |
| -------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Documented** | Read in Hostinger's public help pages on 5 December 2026. It describes plans in general, and Hostinger says limits can change without notice. Not evidence about this account |
| **Observed**   | Seen on the owner's account, with the date. Empty until the owner runs the checks below                                                                                       |
| **Needed**     | What the application requires                                                                                                                                                 |

The Observed column comes from the hosting investigation of 11 December
2026 (12 December UTC), carried out by a separate session over SSH and
HTTPS with the owner's authorisation; its report is kept outside the
repository. It says which values were seen **at first** and which **since
the owner's changes** that evening, including the database and cron
experiments the owner authorised, and what is still unconfirmed.
"[I]" marks an inference, "[D]" the documentation. A summary is in
[Observed on the account](#observed-on-the-account-11-december-2026).

## 1. The checklist

| #   | Capability                       | Needed                                                                                                                                                                                                                                                                                                                                                                                     | Documented                                                                                                                             | Observed                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| --- | -------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Plan and plan version            | To know which limits apply                                                                                                                                                                                                                                                                                                                                                                 | "Unlimited" is the current name of the Business tier. Limits differ by plan version (v1 to v7); an account keeps the version it bought | Not read yet. Memory of 2048 MB matches the Unlimited/Business tier [I]                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| 2   | PHP version                      | 8.4                                                                                                                                                                                                                                                                                                                                                                                        | 8.2 to 8.5 selectable; 8.3 is the default. One version for every site on the plan                                                      | 8.0 to 8.5 installed. **At first** 8.3.37 for the web and plain `php`; **since the owner's change** 8.4.28, at `/opt/alt/php84/usr/bin/php`                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| 3   | PHP extensions                   | `imagick` or `gd`, `pdo_mysql`, `mbstring`, `intl`, `bcmath`, `exif`, `fileinfo`, `zip`, `sodium`, `openssl`, `curl`, `gmp` or `bcmath`                                                                                                                                                                                                                                                    | Toggled in the control panel. **`imagick`, `gd` and WebP are not mentioned anywhere**                                                  | On 8.4 all needed except `sodium`, plus `dom`, `pcntl`, `posix`, `opcache`. **At first** `sodium` was not loaded and `proc_open` was disabled; **after the owner's change** `sodium` loads on the 8.4 command line (the web not rechecked) and web PHP started a child process with `proc_open`. `system`, `exec`, `shell_exec`, `passthru`, `popen`, `symlink`, `link` stay disabled                                                                                                                                                                                                    |
| 4   | WebP writing                     | The image library must encode WebP                                                                                                                                                                                                                                                                                                                                                         | Not documented                                                                                                                         | ImageMagick 7.1.2 through `imagick`, writing WebP and AVIF, reading HEIC and TIFF, with colour profiles. A 12-megapixel JPEG resized to 2400 px WebP in 1.8 s, peak about 470 MB. A 60-megapixel photograph is untested                                                                                                                                                                                                                                                                                                                                                                  |
| 5   | MariaDB version                  | Close to the `mariadb:11` used in development                                                                                                                                                                                                                                                                                                                                              | MariaDB, InnoDB only; no version stated (an example shows 11.8)                                                                        | **12.3.4**, not 11.8. READ COMMITTED by default; idle connections closed after 20 s; `utf8mb4_unicode_ci` whatever the client asks; binary log off. **About 20 new connections in a burst for the whole account, then refused for about a second.** 75 connections per user; statements stopped after 120 s. The user has every privilege on its own database only. The shop's rules (generated columns under unique indexes, CHECK rules, foreign keys, JSON checks) hold; two buyers of one original behave as required; a small dump restored with identical checksums (experiment 2) |
| 6   | Upload and POST size             | At least 32 MB, for a 25 MB photograph                                                                                                                                                                                                                                                                                                                                                     | Up to 2048 MB on Unlimited v6; adjustable in the control panel                                                                         | 2048 MB, read through the web. 1, 5 and 26 MB uploads arrived intact on staging                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| 7   | PHP memory limit                 | At least 512 MB for a 60 megapixel image                                                                                                                                                                                                                                                                                                                                                   | Up to 2048 MB on Unlimited v6                                                                                                          | 2048 MB, read through the web                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| 8   | PHP execution time               | 60 s for the web; several minutes for cron                                                                                                                                                                                                                                                                                                                                                 | 360 s. A cron run-time limit is not documented                                                                                         | 360 s for the web; a 75-second request completed; work after the response finished. Cron untested                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| 9   | Cron                             | Every minute                                                                                                                                                                                                                                                                                                                                                                               | Unlimited jobs on this tier. **Minimum frequency not documented.** Schedules are in UTC                                                | Every minute, set up in hPanel only (no `crontab`). A run of 5½ minutes was not cut off, and no second run started while it ran. PHP 8.4 with `sodium` and `proc_open` (experiment 3)                                                                                                                                                                                                                                                                                                                                                                                                    |
| 10  | SSH                              | Key sign-in; `rsync` or `scp`; `php` on the command line                                                                                                                                                                                                                                                                                                                                   | Included; port 65002; keys supported; Composer present. `git` and `rsync` not documented                                               | Key sign-in on port 65002 with `bash`. `git` 2.43, `rsync` 3.1.3, Composer 2.9.8, `tar`, `gzip`, `sha256sum`, `openssl` 1.1.1k, `flock`, `timeout`. No `crontab`, `systemctl`, `screen`, `tmux`, `jq`, `xz`, `zstd`                                                                                                                                                                                                                                                                                                                                                                      |
| 11  | Document root                    | Serve only Laravel's `public/` folder                                                                                                                                                                                                                                                                                                                                                      | **Fixed for a main domain.** A subdomain can be given its own folder; whether that folder may be `…/public` is not documented          | Main site at `~/domains/corneliahull.com/public_html` (fixed [D]). Staging was **at first** a folder inside it, answering at both addresses; **since the owner's change** it is its own website with its own folder. `open_basedir` is empty: PHP reads private folders above the public one                                                                                                                                                                                                                                                                                             |
| 12  | Symbolic links                   | `public/storage` link; switching releases                                                                                                                                                                                                                                                                                                                                                  | Not documented                                                                                                                         | PHP's `symlink()` and `link()` are disabled; `ln -s` works in the shell, and the web server follows links for static files (folders 0711, files 0644). **PHP reached through a switched link kept running the old release for 30 s or more**; a private pointer file read by a front controller was right on every request                                                                                                                                                                                                                                                               |
| 13  | Subdomain and HTTPS              | `staging.corneliahull.com` with a certificate                                                                                                                                                                                                                                                                                                                                              | Free certificates for domains and subdomains, installed automatically                                                                  | Let's Encrypt for the main site, `www` and `staging`; HTTP redirects to HTTPS                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| 14  | Password-protecting a site       | Staging hidden from the public                                                                                                                                                                                                                                                                                                                                                             | A "Password protect directories" tool exists and writes to `.htaccess`                                                                 | `.htaccess` Basic authentication covers PHP and static files; one exact address (the Stripe webhook) can be let through, nothing wider                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| 15  | Web server                       | Honour `.htaccess` rewrites and headers                                                                                                                                                                                                                                                                                                                                                    | LiteSpeed, per a Hostinger tutorial; no support page states it                                                                         | LiteSpeed. The application's `.htaccess` routes; headers, the dotfile block and the block on PHP under `storage/` work. The application's 500 and 503 (with `Retry-After`) arrive unchanged                                                                                                                                                                                                                                                                                                                                                                                              |
| 16  | Disk space and file count        | Sources, three sizes each, and releases                                                                                                                                                                                                                                                                                                                                                    | 50 GB and 600,000 files on Unlimited v6                                                                                                | 676 KB and 162 files in use. Limits not read in hPanel                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| 17  | CPU, memory, processes           | One image conversion at a time                                                                                                                                                                                                                                                                                                                                                             | 2 CPU, 3 GB, 60 PHP workers on Unlimited v6                                                                                            | Not read in hPanel                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| 18  | Outbound mail                    | Invitations, password resets; later, order emails                                                                                                                                                                                                                                                                                                                                          | SMTP on ports 465 and 587; port 25 closed. A bundled mailbox sends 100 messages a day; PHP `mail()` 100 a day                          | Ports 465 and 587 open, 25 blocked; no message sent. MX and SPF present, DMARC `p=none`; DKIM not checked                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| 19  | Long-running processes           | None needed                                                                                                                                                                                                                                                                                                                                                                                | Not supported; cron is the documented alternative                                                                                      | Nothing to supervise a process: no `systemctl`, `supervisorctl`, `screen` or `tmux`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| 20  | Backups                          | To know what the host already keeps                                                                                                                                                                                                                                                                                                                                                        | Daily on this tier, kept 7 days; restore from the control panel                                                                        | Not read                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| 21  | Outbound HTTPS, inbound webhooks | Stripe, in Phase 5. Check D12                                                                                                                                                                                                                                                                                                                                                              | Outbound ports open except 25. Webhooks not mentioned                                                                                  | HTTPS out to Stripe, GitHub, Doppler, S3 and B2 works. Through the staging password, a 250 KB body and a `Stripe-Signature` header reached PHP unchanged. A real Stripe delivery is untested                                                                                                                                                                                                                                                                                                                                                                                             |
| 22  | Node                             | Not needed: assets are built in CI                                                                                                                                                                                                                                                                                                                                                         | Available for Node apps; irrelevant here                                                                                               | 18.20 to 24.24 by full path; `node` and `npm` run over SSH; not on the `PATH`; nothing would keep a process running. Not used (`D-282`)                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| 23  | The visitor's network address    | The application must see each visitor's own address, not one shared by a proxy or CDN in front of the site. The Contact form allows 5 messages and 30 posts an hour per address (`D-147`, `D-154`): behind a shared address all visitors would share them. If there is a proxy, Laravel's trusted-proxy setting is needed, naming only the host's proxies; it is not set today, on purpose | Not documented                                                                                                                         | On staging (no CDN) `REMOTE_ADDR` is the visitor's own; forged forwarding headers pass through unchanged, so they must not be trusted. **Production is behind Hostinger's CDN**, through which the address is untested                                                                                                                                                                                                                                                                                                                                                                   |

### Observed on the account (11 December 2026)

**What the owner changed in hPanel that evening**, after the first
readings: staging became its own website (it had been a folder inside the
main site's, answering at both addresses), PHP 8.4 was selected, `sodium`
was enabled (it took a second attempt) and `proc_open` was allowed.
Hostinger's CDN is off for staging and on for production.

**Settled by observation**

- The PHP the site needs, on 8.4, with Imagick writing WebP; limits far
  above the photo pipeline's.
- The layout: releases and photographs can live in private folders above
  the public one, on the same filesystem, so a rename is atomic.
- **Activation** (experiment 1, authorised by the owner, on staging, its
  files removed): PHP must not be switched through a symbolic link. A
  fixed public folder with a small front controller that reads a private
  pointer file was right on the first request after every switch and in
  30 of 30 requests during constant switching. Static files can go
  through a link made with `ln -s` (`D-285`, a candidate).
- `flock` is respected between web PHP and the command line, both ways;
  an exclusive lock waited for a running web request.
- Password protection for staging, with the Stripe webhook's address let
  through.
- The database (experiment 2, in a throwaway database the owner made):
  the shop's rules hold on 12.3, row locking behaves as the shop expects,
  and a dump restores exactly.
- Cron (experiment 3): every minute, a run of 5½ minutes not cut off, and
  no second run while one is running.

**Findings with consequences**

- **One Unix user for both sites.** Separate folders, databases and keys
  prevent accidents; they do not stop code running in staging from
  reading production's files. Accepted for private staging only, and
  provisionally (`D-283`).
- **MariaDB 12.3 with a 20-second idle timeout**, not the 11.8 of
  development. The test suite runs against a server set up the same way
  ([host-matched database](host-matched-database.md)).
- **About 20 new database connections a second for the whole account.**
  Beyond that a connection is refused (`[2002] Operation not permitted`)
  for about a second. Each PHP request opens its own, and the Studio's
  artwork list can ask for 30 thumbnails through PHP at once, so some
  could fail. Measured from the command line; through the web it is
  inferred. Measured locally, the list opened up to 24 in one second.
  Both remedies the hosting report suggested are built (12 December): a
  brief, jittered retry of that one error on connecting, and lazy
  thumbnails. See [database connections](plans/database-connections.md).
- **A CDN in front of production**, and the server answers around it. How
  it treats a password, `Cache-Control` and the visitor's address is
  untested (row 23).
- **An unexplained token file** in the home folder, readable by any PHP
  on the account. It was not opened; the owner is to find out what it is
  for, without sending its contents to anyone.
- Cron is set up in hPanel only, and nothing supervises a process: the
  scheduler and the queue run from one cron entry, not as daemons.

**Still to be confirmed by experiment or on staging**

- Whether the Studio's artwork list meets the connection limit through
  the web.
- `sodium` in web PHP; a 60-megapixel photograph; one real email; Stripe
  in test mode end to end; a full backup and restore.
- For production: the CDN and the visitor's address, plan limits and the
  host's own backups.

### What the documentation already changes

- **The document root was the main risk** (settled on 11 December: a
  fixed public folder with a front controller and a private pointer;
  see above). The brief assumed the web root
  could be pointed at `public/`. For a main domain the documentation says
  it cannot. Two documented-or-plausible ways round it are to be tested on
  the account: a subdomain whose folder is the release's `public/`, and
  keeping the application above the web root with only the contents of
  `public/` inside it. Rows 11 and 12 decide the deploy layout for both
  staging and production.
- **Mail volume is low but enough** for a studio with two users. It will
  matter again for order emails in Phase 5.
- The documented size, memory and time limits are far above what the
  photo pipeline needs. The open question is only whether the image
  library is present and writes WebP.

## 2. How to check

Nothing here changes the account. Do not paste passwords or keys anywhere;
none of these commands prints one.

For the deployment work, the minimal read-only discovery (A, B without its
`symlinks` line, the readable items of D, and a few additions) and the
separately authorised activation experiment are listed in
[deployment-engineering.md §5](plans/deployment-engineering.md#5-minimal-hostinger-capability-discovery).

### A. In the control panel (hPanel)

1. **Hosting → Plan details:** the plan name and the plan version (row 1).
   Note the disk and file ("inode") usage shown there (row 16).
2. **Advanced → PHP Configuration:** the PHP version in use and whether
   8.4 is offered (row 2). On the **PHP extensions** tab, whether
   `imagick` and `gd` are listed and ticked (row 3). On the **PHP
   options** tab, the values of `memory_limit`, `max_execution_time`,
   `upload_max_filesize`, `post_max_size` and `max_input_vars` (rows 6
   to 8).
3. **Advanced → Cron Jobs:** the smallest interval the form offers (row
   9). Do not create a job.
4. **Advanced → SSH Access:** whether it is on, and the host, port and
   username shown (row 10). The username is not secret; the password is.
5. **Domains → Subdomains:** whether `staging` could be added and what
   the "custom folder" field accepts (rows 11 and 13). Do not create it
   yet.
6. **Files → Backups:** what is listed and how far back (row 20).
7. **Emails:** whether a mailbox exists on the domain, and the plan's
   sending limit (row 18).
8. **Databases → phpMyAdmin**, on any existing database: run
   `SELECT VERSION();` (row 5).

### B. Over SSH

If SSH is on, sign in and paste this as one block. It only reads. Plain
`php` follows whatever version hPanel has selected, so the block names
the 8.4 build by its full path; scripts should always do the same.

```sh
PHP=/opt/alt/php84/usr/bin/php
echo "== system";      uname -srm; nproc 2>/dev/null; free -m 2>/dev/null | head -2
echo "== php";         command -v php; php -v | head -1; "$PHP" -v | head -1
echo "== php builds";  ls /opt/alt 2>/dev/null | tr '\n' ' '; echo
echo "== extensions";  "$PHP" -m | grep -iE '^(imagick|gd|pdo_mysql|mbstring|intl|bcmath|exif|fileinfo|zip|sodium|openssl|curl|gmp)$' | tr '\n' ' '; echo
echo "== limits (command line)"
"$PHP" -r 'foreach (["memory_limit","max_execution_time","upload_max_filesize","post_max_size","max_input_vars","disable_functions"] as $k) echo $k, " = ", ini_get($k), "\n";'
echo "== imagick webp"; "$PHP" -r 'echo extension_loaded("imagick") ? (in_array("WEBP", Imagick::queryFormats("WEBP")) ? "yes" : "no") : "imagick not loaded", "\n";'
echo "== imagick limits"; "$PHP" -r 'if (extension_loaded("imagick")) foreach (["MEMORY","MAP","AREA","DISK","THREAD"] as $r) echo $r, " = ", Imagick::getResourceLimit(constant("Imagick::RESOURCETYPE_".$r)), "\n";'
echo "== gd";          "$PHP" -r 'if (function_exists("gd_info")) { $g = gd_info(); echo "webp = ", var_export($g["WebP Support"] ?? false, true), "\n"; } else echo "gd not loaded\n";'
echo "== database";    (mariadb --version || mysql --version) 2>/dev/null
echo "== tools";       for t in git rsync scp composer composer2 node crontab; do printf '%s: %s\n' "$t" "$(command -v $t || echo no)"; done
echo "== symlinks";    d=$(mktemp -d) && ln -s "$d" "$d/link" && echo ok; rm -rf "$d"
echo "== disk";        df -h "$HOME" | tail -1; quota -s 2>/dev/null | tail -2
echo "== layout";      ls -d "$HOME"/domains/*/ 2>/dev/null | sed "s#$HOME#~#"
echo "== cron";        crontab -l 2>/dev/null | grep -vc '^#' | sed 's/$/ job(s) defined/'
```

The command line can have different limits from the web. The values that
matter for uploads are the ones in step A.2.

### C. What cannot be learned without trying

These are settled during the staging deployment, once approved, each as a
small reversible test: whether a subdomain can serve a `public/` folder
(row 11); whether cron really fires every minute and how long a run may
last (rows 8 and 9); whether a 60 megapixel sample converts within the
limits (rows 4, 7 and 17); whether mail from the application arrives (row
18); whether the password protection covers every address (row 14).

### D. Added by the security reviews

To be run when the account can be reached; each has an acceptable answer.

1. **Database.** `SELECT VERSION(), @@innodb_snapshot_isolation,
   @@transaction_isolation, @@log_bin, @@binlog_format;` Acceptable: the
   binary log off, or in ROW or MIXED format. In STATEMENT format the
   protection of `D-118` and `D-157` is skipped, and the application
   logs a warning saying so: an owner's reset can then fail while the
   person's session is saved, and a save of a piece or page can fail
   (500, nothing saved, sent again by the editor) when the queue finishes
   one of its photographs at the same moment.
   1a. **Database, for the shop (`D-165`, `D-181`). Required before live
   commerce.** The server must support stored generated columns under a
   unique index, enforce CHECK constraints, and have the `utf8mb4_bin`
   collation; and a second buyer of the same original must be made to
   wait and then be refused. The queries of
   `tests/Feature/Shop/OneBuyerAtATimeTest.php` are the ones to run
   there. Verified only on MariaDB 11.8 in development.

    _How to run it on the host_, without touching the shop's own tables.
    Over SSH, with the database's own user (`mysql -u … -p <database>`,
    the details from hPanel; never typed into a file that is kept). Four
    rules, each a stored generated column under a unique index, are what
    stops two buyers of one original, two live checkouts of one order, two
    orders of one quote, and two live quotes of one request. The check
    makes four small tables of its own with the same expressions as
    `database/migrations/2026_12_07_100300_create_order_tables.php` and
    `…100800_add_request_pages_quote_drafts_and_request_emails.php`, tries
    each rule, and drops them:

    ```sql
    CREATE TABLE hv_reservations (id INT PRIMARY KEY, artwork_id INT NULL, print_option_id INT NULL,
      quantity INT NOT NULL, state VARCHAR(20) NOT NULL,
      live_artwork_id INT AS (if(state in ('held', 'taken'), artwork_id, null)) STORED, UNIQUE (live_artwork_id),
      CONSTRAINT hv_one_thing CHECK ((artwork_id IS NULL) <> (print_option_id IS NULL)),
      CONSTRAINT hv_quantity CHECK (quantity >= 1 AND (artwork_id IS NULL OR quantity = 1))) ENGINE=InnoDB;
    CREATE TABLE hv_checkouts (id INT PRIMARY KEY, order_id INT NOT NULL, state VARCHAR(20) NOT NULL,
      live_order_id INT AS (if(state in ('starting', 'open', 'paid'), order_id, null)) STORED, UNIQUE (live_order_id)) ENGINE=InnoDB;
    CREATE TABLE hv_orders (id INT PRIMARY KEY, quote_id INT NULL, payment_state VARCHAR(20) NOT NULL,
      token VARCHAR(64) COLLATE utf8mb4_bin NOT NULL UNIQUE,
      live_quote_id INT AS (if(payment_state = 'not_completed', null, quote_id)) STORED, UNIQUE (live_quote_id)) ENGINE=InnoDB;
    CREATE TABLE hv_quotes (id INT PRIMARY KEY, request_id INT NOT NULL, state VARCHAR(20) NOT NULL,
      live_request_id INT AS (if(state in ('sent', 'being_withdrawn', 'paid'), request_id, null)) STORED, UNIQUE (live_request_id)) ENGINE=InnoDB;

    -- 1. One original, one live hold. The second line must fail: "Duplicate entry".
    INSERT INTO hv_reservations (id, artwork_id, quantity, state) VALUES (1, 7, 1, 'held');
    INSERT INTO hv_reservations (id, artwork_id, quantity, state) VALUES (2, 7, 1, 'held');
    -- Released, the piece can be held again: both lines must succeed.
    UPDATE hv_reservations SET state = 'released' WHERE id = 1;
    INSERT INTO hv_reservations (id, artwork_id, quantity, state) VALUES (2, 7, 1, 'taken');
    -- The CHECK rules are enforced: each of these three must fail.
    INSERT INTO hv_reservations (id, artwork_id, print_option_id, quantity, state) VALUES (3, 8, 9, 1, 'held');
    INSERT INTO hv_reservations (id, quantity, state) VALUES (4, 1, 'held');
    INSERT INTO hv_reservations (id, artwork_id, quantity, state) VALUES (5, 8, 2, 'held');

    -- 2. One order, one live checkout. The second must fail; after "closed" a new one must succeed.
    INSERT INTO hv_checkouts VALUES (1, 5, 'open', DEFAULT);
    INSERT INTO hv_checkouts VALUES (2, 5, 'starting', DEFAULT);
    UPDATE hv_checkouts SET state = 'closed' WHERE id = 1;
    INSERT INTO hv_checkouts VALUES (2, 5, 'starting', DEFAULT);

    -- 3. One quote, one order that is not "not completed". The second must fail; the third must succeed.
    INSERT INTO hv_orders VALUES (1, 3, 'waiting', 'Abc', DEFAULT);
    INSERT INTO hv_orders VALUES (2, 3, 'paid', 'abc', DEFAULT);
    INSERT INTO hv_orders VALUES (3, 3, 'not_completed', 'abC', DEFAULT);
    -- The collation tells "Abc" from "abc": this must return exactly one row (id 1).
    SELECT id FROM hv_orders WHERE token = 'Abc';

    -- 4. One request, one live quote. The second must fail; after "replaced" a new one must succeed.
    INSERT INTO hv_quotes VALUES (1, 4, 'sent', DEFAULT);
    INSERT INTO hv_quotes VALUES (2, 4, 'being_withdrawn', DEFAULT);
    UPDATE hv_quotes SET state = 'replaced' WHERE id = 1;
    INSERT INTO hv_quotes VALUES (2, 4, 'sent', DEFAULT);
    ```

    Then the waiting. In a second `mysql` session, while the first holds
    its transaction open:

    ```sql
    -- First session:
    DELETE FROM hv_reservations; START TRANSACTION;
    INSERT INTO hv_reservations (id, artwork_id, quantity, state) VALUES (10, 20, 1, 'held');
    -- Second session: this must WAIT, not answer at once.
    INSERT INTO hv_reservations (id, artwork_id, quantity, state) VALUES (11, 20, 1, 'held');
    -- First session:
    COMMIT;
    -- The second session now answers "Duplicate entry". (Had the first
    -- said ROLLBACK instead, the second would have succeeded.)

    -- Both sessions, at the end:
    DROP TABLE hv_reservations, hv_checkouts, hv_orders, hv_quotes;
    ```

    Acceptable: every line marked "must fail" fails, every other succeeds,
    the second session waits and is then refused, and the collation query
    returns one row. Anything else: the shop must not be turned on there,
    and the result goes to the person who looks after the site. If the
    second session gives up waiting by itself ("Lock wait timeout
    exceeded"), note `SELECT @@innodb_lock_wait_timeout;`: the site
    expects to be allowed to wait a few seconds.

    1b. **The level emails are counted at.** The site sends each email
    about an order or a request at most once, and counts the day's emails,
    inside a transaction at READ COMMITTED
    (`App\Support\ReadCommittedTransaction`). At the server's default
    level MariaDB 11.6 and later refuse to lock a row that changed after
    the transaction's first read (error 1020, "Record has changed since
    last read"), which showed as an email not sent while two were being
    sent at once. Check that the level can be set and holds:
    `SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED; SELECT
   @@transaction_isolation;` must answer `READ-COMMITTED`, and item 1's
    query must not show `@@binlog_format` as `STATEMENT` with `@@log_bin`
    on (then the level is not set at all, the application logs a warning
    once per process, and the 1020 failure can return).

    1c. **If the server is MySQL and not MariaDB.** Development and the
    tests run on MariaDB 11.8 only. Known differences that matter here:
    - CHECK constraints are enforced only from MySQL 8.0.16; before that
      they are read and ignored, and the three "must fail" lines of rule 1
      above would succeed. Not acceptable.
    - The level is named by `@@transaction_isolation` from MySQL 8.0 (5.7
      has `@@tx_isolation`); `@@innodb_snapshot_isolation` does not exist
      and item 1's query fails on that name: leave it out. Error 1020 does
      not arise in MySQL in this way; a conflict shows as a deadlock
      (1213) or a lock wait timeout (1205) instead, both of which the shop
      runs again (`App\Shop\ShopTransaction`).
    - The generated-column expressions use `if(…)`, which both have. Run
      the procedure of 1a whatever the engine: it is the proof, not this
      list.
      Nothing has been run on MySQL. If the host offers only MySQL, the PHP
      test suite must be run against that version before the shop is used.

2. **Lock store.** The cache store must be the database (or Redis or
   Memcached) and the `cache_locks` table must exist. Take a lock in one
   process and try it in a second: the second must be refused.
   2a. **The queue, the cache and the application on one database
   connection.** On this host all three are the database
   (`QUEUE_CONNECTION=database`, `CACHE_STORE=database`), and unless
   `DB_QUEUE_CONNECTION`, `DB_CACHE_CONNECTION` and
   `DB_CACHE_LOCK_CONNECTION` name another, they use the application's
   own connection. So a job queued, a limit counted or a lock taken
   inside an open transaction is part of that transaction: undone if it
   rolls back, and not seen by any other process until it commits. The
   shop is written with that in mind (an order's announcement is a row
   written with the change and delivered afterwards), and the
   development and browser-test stacks run in the same arrangement; the
   PHP tests do not (there the queue runs at once). It has not been
   audited line by line for this review. What to check on the host is
   that the three settings
   are what is expected: `php artisan about` shows the cache and queue
   drivers; `php artisan tinker --execute="echo config('queue.connections.database.connection') ?? 'default', ' ', config('cache.stores.database.connection') ?? 'default', ' ', config('cache.stores.database.lock_connection') ?? 'default';"`
   should print `default default default`. If the host is ever given
   Redis for either, this item is void and the lock test above is the
   one that counts.
   2b. **Failed jobs.** The table `failed_jobs` must exist (`php artisan
   queue:failed` answers without an error). An email about an order or a
   request is tried for about a day; when it fails for good its job is
   kept there and the order's or request's history says the email could
   not be sent. Emails that carry a link to a quote are stored encrypted,
   in the queue and in `failed_jobs`. Failed jobs older than fourteen
   days are removed daily by the scheduler (`queue:prune-failed
   --hours=336`): check after two weeks of staging that old ones are
   going (`php artisan queue:failed` lists none older), which also shows
   that the scheduler's daily tasks run. Nobody should run `queue:retry
   all` on the shop's emails without reading what they are: a retried
   email goes out again.
3. **Workers and time limits.** The web server's own request time limit
   and the plan's limit on PHP processes. Acceptable: room for two or
   three waiting tabs beside public visitors.
4. **Mail.** Time one message sent from the host (under three seconds),
   and learn the real daily allowance, to set `D-116`'s ceiling.
   4a. **The mailbox's daily allowance against the shop's emails.** The
   site keeps daily ceilings of its own: `SHOP_ORDER_EMAILS_PER_DAY` (40:
   emails about orders), `SHOP_REQUEST_ACKNOWLEDGEMENTS_PER_DAY` (20) and
   `MAIL_OUTSIDER_DAILY_LIMIT` (40: once that many emails of any kind
   have gone in a day, those a stranger can cause stop; `config/site.php`
   and `config/shop.php` say exactly what each counts). Past a ceiling an
   email is not sent and the history says so ("the day’s limit for emails
   about orders had been reached"); it is not sent later. The host's
   documented allowance is about 100 messages a day for the whole site
   and is not yet verified. How the three ceilings add up on the busiest
   day they permit has not been worked out for this review; until it is,
   take their sum, 100, as what the site may try to send, which leaves
   nothing to spare. Either the real allowance must be comfortably more,
   or the ceilings must be lowered to fit:
   if the host refuses a message first, the site sees a failure, tries
   for about a day, and then writes "could not be sent". One order sends
   two emails when it is paid (the buyer's and the studio's) and one for
   each parcel, so forty a day is roughly thirteen orders; raise it, within
   the host's allowance, before a day that is expected to be busier.
5. **Buffering.** Send a large file slowly and note when PHP starts.
   Acceptable: only after the whole body has arrived.
6. **"Try again" through the host.** On staging, hold a session lock and
   send a request: the application's own 503 page and `Retry-After` must
   arrive, not the host's error page.
7. **Deferred work.** Whether work deferred until after the response
   really runs after it is sent (keeps "Forgot your password?" equally
   quick for every address).
8. **Deploy.** Never `cache:clear` or `optimize:clear` on the serving
   site.
9. **ImageMagick policy.** `php -r 'echo Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME);'`
   Acceptable: 0 or unlimited. If the host's policy sets a time limit, the
   queue worker must be started afresh by cron for each run
   (`queue:work --stop-when-empty`), never left running (`D-135`).
10. **Queued mail.** The email that tells the studio of a visitor's
    message is sent by the queue, not by the visitor's request (`D-147`).
    Assumed: cron runs the queue every minute, so it arrives within a
    minute or two. If cron cannot run that often, the message is still
    stored and listed in the studio; only the email is late.
11. **Search engines.** `SITE_ALLOW_INDEXING` is on by default only when
    `APP_ENV=production` (`D-149`). Staging runs as production, so its
    environment must set `SITE_ALLOW_INDEXING=false`. Check on staging:
    `/robots.txt` says `Disallow: /` and every page has
    `<meta name="robots" content="noindex, nofollow">`. Check at launch:
    `/robots.txt` names `/sitemap.xml` at the real address (it comes from
    `APP_URL`), and no file `public/robots.txt` or `public/sitemap.xml`
    is deployed in front of the routes.

12. **Stripe: out, in, and the clock (row 21; [stripe.md](stripe.md)).
    Required before any test-mode payment on the host.** Nothing here has
    been checked; the Stripe gateway itself is unverified.
    - _Out._ `php artisan shop:check-gateway` on the host, with test keys
      set. Acceptable: Stripe is reached (HTTPS to `api.stripe.com`, port
      443, TLS 1.2 or later) well inside the site's limits of 3 seconds to
      connect and 10 in all, and the command ends with "Nothing wrong was
      found".
    - _The clock._ The same command reports the difference between the
      server's clock and Stripe's. Acceptable: a few seconds. Over a
      minute it fails: payment pages are asked to close at a set time, and
      a message signed more than five minutes from the server's "now" is
      refused.
    - _In._ Stripe must be able to `POST` to
      `/payments/stripe/messages` from the internet with no password, and
      the request must arrive unchanged: the body byte for byte (no proxy,
      CDN or security module re-encoding, decompressing or rewriting it)
      and the `Stripe-Signature` header intact. The signature is over the
      exact bytes, so any change shows as every delivery answered 400.
      Check: send a test event from Stripe's dashboard to the staging
      endpoint. Acceptable: 200.
    - _Password protection._ Staging sits behind the host's password
      (row 14). Stripe cannot give one. That one address, for `POST` only,
      has to be let through, and nothing else. It answers only to a valid
      signature and says nothing otherwise. Whether hPanel can except one
      path is not known; if it cannot, test-mode checks on staging need
      another arrangement, for the owner to decide.
    - _Body size and time._ The host must pass a body of up to 256 KB to
      PHP and allow the request 15 seconds: the site asks Stripe for the
      facts before it answers.
    - _A firewall or "bot protection"_ in front of the site must not
      challenge or block Stripe's requests. Stripe publishes the addresses
      it sends from; allow-listing them is optional, the signature is the
      proof.

### The visitor's network address (row 23)

Once the staging site answers: visit it from two different connections
(say home broadband and a phone on mobile data) and note each
connection's public address from any "what is my IP" page. Then look at
the address the server recorded for those two visits, in the web
server's access log (hPanel → Websites → Analytics or the access log
file over SSH, wherever the account shows it).

- Each visit recorded with its own connection's address: nothing to do.
- Both recorded with the same address, or with one that belongs to
  neither connection: a proxy or CDN stands in front of the application
  and every visitor would share the Contact form's hourly numbers. Pass
  that on, with the proxy's address. The fix is Laravel's trusted-proxy
  setting naming only the host's proxies; it is deliberately not
  configured before this is known.

The access log shows what the web server saw; the steward will confirm
what the application itself sees on staging before the form is relied on.

**The shop counts by network address too** (after the review of Phase
5). Behind an address shared by a proxy, every buyer would share:

- how many unpaid orders may be waiting at once from one address
  (`SHOP_MAX_UNPAID_PER_ADDRESS`, 6), and the wait before an original
  that was let go unpaid can be checked out again from the same address
  (`SHOP_HOLD_COOLDOWN_MINUTES`, 10). With one address for everyone, the
  seventh unpaid order in the shop would be refused whoever started it,
  and one buyer leaving a piece unpaid would make every other buyer wait
  ten minutes for it;
- how often "Go to the payment page", "Pay for this" and "Cancel this order"
  may be pressed in a minute (12, 12 and 10 from one address);
- the request forms, which have the Contact form's numbers.

So this check must be done before the shop is turned on, not only before
the Contact form is relied on. If the host does show one address for all
and the trusted-proxy setting cannot be made right at once, set
`SHOP_HOLDS_BY_ADDRESS=false`: the two holding limits are then counted
by browser only, as before the review, which a visitor who clears her
cookies escapes. That is weaker, and for the owner to accept knowingly;
the limits on pressing stay as they are and would need the same fix.

## Deployment rehearsal checks

For the [deployment tool proposal](plans/deployment-tool.md), the existing
checks above establish the runtime prerequisites. During an approved host
rehearsal, also record the following observations for that account.

- A same-filesystem A/B release switch and switch back. Check the first
  uncached PHP and static responses over HTTPS after each switch, including
  assets from an open page on the previous release. Check how the server
  resolves a private application path from the fixed web root and whether
  staging's auth rules apply to the static and dynamic surface and aliases.
- Whether SSH credentials can restrict changes to one target. Record the
  limits for same-account isolation, observed CLI and web PHP versions,
  cron's PHP path and cadence, file locks visible to web and cron, and the
  available bytes and file count with rollback and backup headroom.
- A maintenance window with an in-flight request and a cron job. Check that
  new writes get 503, the existing writers finish before the backup starts,
  and cron resumes on the selected release. Confirm media and private paths
  still follow the intended access rules after both switch directions.
- A dump with the target DB user's actual grants, a paired encrypted media
  backup retrieved from the proposed off-host destination, and a verified
  restore into separately provisioned rehearsal storage and DB. Record
  elapsed capture and recovery time and keep credentials and data out of the
  record.

## 3. Sources

Hostinger help pages read on 5 December 2026, under
`hostinger.com/support/`: plan limits (`10717644`, `6976044`), PHP version
and options (`1575755`, `4667515`), databases (`1583226`), cron
(`1583765`, `1583465`), SSH (`1583245`, `5634532`), Composer (`5792078`),
document root (`1583494`), Laravel (`6152127`, written for Laravel 8),
subdomains (`1583405`), password protection (`1583470`), email limits
(`4625828`), daily backups (`1665153`).

Where the pages disagree with each other, the row above says "not
documented" rather than choosing one.
