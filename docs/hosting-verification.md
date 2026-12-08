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

The steward has no access to the account. **Nothing in the Observed
column has been filled in yet.**

## 1. The checklist

| #   | Capability                       | Needed                                                                                                                                                                                                                                                                                                                                                                                     | Documented                                                                                                                             | Observed |
| --- | -------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------- | -------- |
| 1   | Plan and plan version            | To know which limits apply                                                                                                                                                                                                                                                                                                                                                                 | "Unlimited" is the current name of the Business tier. Limits differ by plan version (v1 to v7); an account keeps the version it bought |          |
| 2   | PHP version                      | 8.4                                                                                                                                                                                                                                                                                                                                                                                        | 8.2 to 8.5 selectable; 8.3 is the default. One version for every site on the plan                                                      |          |
| 3   | PHP extensions                   | `imagick` or `gd`, `pdo_mysql`, `mbstring`, `intl`, `bcmath`, `exif`, `fileinfo`, `zip`, `sodium`, `openssl`, `curl`, `gmp` or `bcmath`                                                                                                                                                                                                                                                    | Toggled in the control panel. **`imagick`, `gd` and WebP are not mentioned anywhere**                                                  |          |
| 4   | WebP writing                     | The image library must encode WebP                                                                                                                                                                                                                                                                                                                                                         | Not documented                                                                                                                         |          |
| 5   | MariaDB version                  | Close to the `mariadb:11` used in development                                                                                                                                                                                                                                                                                                                                              | MariaDB, InnoDB only; no version stated (an example shows 11.8)                                                                        |          |
| 6   | Upload and POST size             | At least 32 MB, for a 25 MB photograph                                                                                                                                                                                                                                                                                                                                                     | Up to 2048 MB on Unlimited v6; adjustable in the control panel                                                                         |          |
| 7   | PHP memory limit                 | At least 512 MB for a 60 megapixel image                                                                                                                                                                                                                                                                                                                                                   | Up to 2048 MB on Unlimited v6                                                                                                          |          |
| 8   | PHP execution time               | 60 s for the web; several minutes for cron                                                                                                                                                                                                                                                                                                                                                 | 360 s. A cron run-time limit is not documented                                                                                         |          |
| 9   | Cron                             | Every minute                                                                                                                                                                                                                                                                                                                                                                               | Unlimited jobs on this tier. **Minimum frequency not documented.** Schedules are in UTC                                                |          |
| 10  | SSH                              | Key sign-in; `rsync` or `scp`; `php` on the command line                                                                                                                                                                                                                                                                                                                                   | Included; port 65002; keys supported; Composer present. `git` and `rsync` not documented                                               |          |
| 11  | Document root                    | Serve only Laravel's `public/` folder                                                                                                                                                                                                                                                                                                                                                      | **Fixed for a main domain.** A subdomain can be given its own folder; whether that folder may be `…/public` is not documented          |          |
| 12  | Symbolic links                   | `public/storage` link; switching releases                                                                                                                                                                                                                                                                                                                                                  | Not documented                                                                                                                         |          |
| 13  | Subdomain and HTTPS              | `staging.corneliahull.com` with a certificate                                                                                                                                                                                                                                                                                                                                              | Free certificates for domains and subdomains, installed automatically                                                                  |          |
| 14  | Password-protecting a site       | Staging hidden from the public                                                                                                                                                                                                                                                                                                                                                             | A "Password protect directories" tool exists and writes to `.htaccess`                                                                 |          |
| 15  | Web server                       | Honour `.htaccess` rewrites and headers                                                                                                                                                                                                                                                                                                                                                    | LiteSpeed, per a Hostinger tutorial; no support page states it                                                                         |          |
| 16  | Disk space and file count        | Sources, three sizes each, and releases                                                                                                                                                                                                                                                                                                                                                    | 50 GB and 600,000 files on Unlimited v6                                                                                                |          |
| 17  | CPU, memory, processes           | One image conversion at a time                                                                                                                                                                                                                                                                                                                                                             | 2 CPU, 3 GB, 60 PHP workers on Unlimited v6                                                                                            |          |
| 18  | Outbound mail                    | Invitations, password resets; later, order emails                                                                                                                                                                                                                                                                                                                                          | SMTP on ports 465 and 587; port 25 closed. A bundled mailbox sends 100 messages a day; PHP `mail()` 100 a day                          |          |
| 19  | Long-running processes           | None needed                                                                                                                                                                                                                                                                                                                                                                                | Not supported; cron is the documented alternative                                                                                      |          |
| 20  | Backups                          | To know what the host already keeps                                                                                                                                                                                                                                                                                                                                                        | Daily on this tier, kept 7 days; restore from the control panel                                                                        |          |
| 21  | Outbound HTTPS, inbound webhooks | Stripe, in Phase 5. Check D12                                                                                                                                                                                                                                                                                                                                                              | Outbound ports open except 25. Webhooks not mentioned                                                                                  |          |
| 22  | Node                             | Not needed: assets are built in CI                                                                                                                                                                                                                                                                                                                                                         | Available for Node apps; irrelevant here                                                                                               |          |
| 23  | The visitor's network address    | The application must see each visitor's own address, not one shared by a proxy or CDN in front of the site. The Contact form allows 5 messages and 30 posts an hour per address (`D-147`, `D-154`): behind a shared address all visitors would share them. If there is a proxy, Laravel's trusted-proxy setting is needed, naming only the host's proxies; it is not set today, on purpose | Not documented                                                                                                                         |          |

### What the documentation already changes

- **The document root is the main risk.** The brief assumed the web root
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

If SSH is on, sign in and paste this as one block. It only reads.

```sh
echo "== system";      uname -srm; nproc 2>/dev/null; free -m 2>/dev/null | head -2
echo "== php";         command -v php; php -v | head -1
echo "== php builds";  ls /opt/alt 2>/dev/null | tr '\n' ' '; echo
echo "== extensions";  php -m | grep -iE '^(imagick|gd|pdo_mysql|mbstring|intl|bcmath|exif|fileinfo|zip|sodium|openssl|curl|gmp)$' | tr '\n' ' '; echo
echo "== limits (command line)"
php -r 'foreach (["memory_limit","max_execution_time","upload_max_filesize","post_max_size","max_input_vars","disable_functions"] as $k) echo $k, " = ", ini_get($k), "\n";'
echo "== imagick webp"; php -r 'echo extension_loaded("imagick") ? (in_array("WEBP", Imagick::queryFormats("WEBP")) ? "yes" : "no") : "imagick not loaded", "\n";'
echo "== imagick limits"; php -r 'if (extension_loaded("imagick")) foreach (["MEMORY","MAP","AREA","DISK","THREAD"] as $r) echo $r, " = ", Imagick::getResourceLimit(constant("Imagick::RESOURCETYPE_".$r)), "\n";'
echo "== gd";          php -r 'if (function_exists("gd_info")) { $g = gd_info(); echo "webp = ", var_export($g["WebP Support"] ?? false, true), "\n"; } else echo "gd not loaded\n";'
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
2. **Lock store.** The cache store must be the database (or Redis or
   Memcached) and the `cache_locks` table must exist. Take a lock in one
   process and try it in a second: the second must be refused.
3. **Workers and time limits.** The web server's own request time limit
   and the plan's limit on PHP processes. Acceptable: room for two or
   three waiting tabs beside public visitors.
4. **Mail.** Time one message sent from the host (under three seconds),
   and learn the real daily allowance, to set `D-116`'s ceiling.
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
