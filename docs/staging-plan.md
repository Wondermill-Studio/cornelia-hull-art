# Staging plan

**Status: installation prepared, not performed.** The hosting checks are
done ([hosting verification](hosting-verification.md)), the release tool
is built and rehearsed, and the installation is written up step by step
in [staging-install.md](staging-install.md) (`D-290`, `D-291`). Nothing
external has been created, changed or deployed by this work; the
installation waits for the owner's authorisation and is done with him.
It fills in the outline in the
[Phase 3 plan](plans/phase-3-studio-and-catalog.md#11-host-verification-and-private-staging).

## 1. Purpose

A private copy of the site on the owner's hosting, so that Cornelia can
do the [usability exercise](guide/usability-exercise.md) from her own
laptop, and so that everything marked "depends on the host" can be
checked on the real host. It is kept for later phases.

It is not production: it has no real buyers, no live payment keys, and
nothing that exists only there.

## 2. What it is

| Matter             | Plan                                                                                                                                                                                                                                   | Depends on the host                                         |
| ------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------- |
| Address            | `staging.corneliahull.com`                                                                                                                                                                                                             | Rows 11 and 13; the owner's approval                        |
| What is deployed   | An owner-selected commit that passes CI and includes the Studio and public gallery. The exercise lets Cornelia use the Studio and see a piece arrive on the public site                                                                | No                                                          |
| Isolation          | Its own database and database user, its own folder and storage, its own application key, the Doppler `stg` config. Nothing shared with a future production site but the account                                                        | Whether the plan allows a second database                   |
| Private            | For now (the owner, 12 Dec 2026, `D-290`): no host password, so Cornelia can review easily; no indexing, and the studio's own sign-in guards everything private. A host password is reconsidered before real catalog content is loaded | Checks B1 to B4 of [staging-install.md](staging-install.md) |
| Search engines     | `SITE_ALLOW_INDEXING=false`: every crawler is turned away and no sitemap is offered (`D-149`). A second measure only                                                                                                                   | No                                                          |
| HTTPS              | The host's certificate for the subdomain; the application refuses plain HTTP                                                                                                                                                           | Row 13                                                      |
| Settings           | `APP_ENV=production`, debug off, errors logged and not shown, database sessions, cache and queue                                                                                                                                       | No                                                          |
| Assets             | Built in CI and uploaded built; no Node on the host                                                                                                                                                                                    | No                                                          |
| Queue and schedule | One cron entry each minute runs the scheduler, which works the queue and stops                                                                                                                                                         | Rows 8 and 9                                                |
| Mail               | Real mail, but only to named addresses (section 4)                                                                                                                                                                                     | Row 18                                                      |
| Payments           | No Stripe key of any kind until the owner approves the test-mode steps of section 8a. Never a live key (`D-164`)                                                                                                                       | Row 21, check D12                                           |
| Cost               | Nothing new is bought. Anything that would cost money goes to the owner first                                                                                                                                                          | No                                                          |

## 3. Deploying and going back

The release tool (`tools/release`, `D-281`, `D-289`, `D-291`) does this;
[staging-install.md](staging-install.md) has the commands. The
[deployment tool proposal](plans/deployment-tool.md) described the
procedure for staging and production. Build from an exact checked
commit and install the verified artifact in a separate release directory.
Staging keeps its own database, media and host configuration across deploys.
The deployment checks the target, stops writers before backing up and
migrating, switches the active release and verifies it. Rehearse both a
code-only rollback against a compatible database and a backup restore into
an isolated target. Keep the artifact digest accepted in UAT for production.

Probe the layout in [hosting verification](hosting-verification.md) first.
The deploy uses the site's private, non-public root for the app and exposes
only approved public files. The exact switch mechanism depends on the
account. Use owner-held SSH access for the first rehearsal. Consider GitHub
deployment credentials after verifying how narrowly the host can scope SSH
access and approving a Doppler service token restricted to `stg`.

## 4. Mail

Staging must send real mail, because sign-in set-up, invitations and
resets cannot be exercised without it. To make sure it never writes to a
stranger:

- Mail goes only to the addresses on a list held in Doppler `stg` (the
  owner's and Cornelia's). Anyone else is taken off the email; an email
  left with nobody is not sent, and a log line says so without the
  address.
- The Contact form stays as built: a visitor's message is stored and the
  studio is told; the visitor is never written to.
- The daily ceilings stay as in production.

The list is built (`App\Security\MailOnlyTo`, with tests) and is off
unless set. It has not been tried on a host: that is one of the checks in
[section 8](#8-checks-on-staging-before-the-exercise).

How it is set: `MAIL_ONLY_TO` in Doppler `stg`, the addresses separated
by commas, for example `owner@example.com, artist@example.com`. Capitals
and spaces do not matter. It is never set in `prd`. After changing it,
the cached settings are rebuilt, as a deploy does.

How it behaves:

- It covers every email the application sends, to, copy and blind copy
  alike, whether sent at once or by the queue.
- A mistake in the list lets fewer people through, never more. An entry
  that is not an address matches nobody. A value with something in it
  but no address (only commas, or addresses separated by semicolons)
  sends to nobody. The log says that the list is not well formed, once
  for each request or queue worker that sends mail, without the entries.
- Only an empty value, or one of nothing but spaces, turns it off.
- An email it withholds has already been counted in the daily ceilings,
  so with the list the ceilings can be reached sooner, never later.
- A signed-in person who asks for an email that is withheld is told so
  (see "What the person sees" below). The studio never says "sent" for an
  email the list held back.
- The application does not refuse to start without the list, because it
  cannot tell staging from production (both run as `production`). That
  the list is set on staging is checked by hand in section 8.

What the person sees (`App\Support\MailNotSent`, with tests). The studio
asks the list beforehand whether it would let the address through, so the
answer is the same whether the email is sent at once or by the queue.

- Owners and administrators see one quiet line at the top of every studio
  screen while the list is set: "This is a test site. It only sends email
  to listed addresses." Editors and visitors do not see it. Who is on the
  list is shown to nobody.
- When the address is not on the list, the confirmation says what was done
  all the same, then: "This is a test site that only sends email to listed
  addresses, so the email to (the address) was not sent." This replaces
  the usual words in these places:
    - People, inviting someone: the invitation is in the list of people
      invited.
    - People, "Send again": the invitation has a new link and the earlier
      one no longer works.
    - People, "Send a new set-up link" (owner): the link was made and any
      earlier one no longer works.
    - People, "Reset second step" (owner): the second step is reset.
    - My account, "Change email address": the address stays as it is. The
      note about the waiting change says the link was not sent, in place
      of "We sent a link to".
    - "Send the confirmation email again", for an address not yet
      confirmed. No account is made unconfirmed today, so this is not
      expected to be seen.
- When the address is on the list, and whenever the list is not set, every
  message is what it is in production.
- The signed-out screens do not change: "Forgot your password?" and a
  paused sign-in answer exactly as in production, listed or not, because
  they must say nothing about which addresses have accounts. Whether such
  an email went out is in the log only.
- Not covered: the activity log still records "a set-up link was emailed"
  for a set-up link or reset whose email was withheld, and the sentence
  under "Confirm your email address" still says a link was emailed. A
  notice the studio sends unasked (to the old address after an email
  change, to the current address when a change is asked for) is withheld
  without a message, since no screen says it was sent.

## 5. Real photographs

Until backups exist (Phase 6), the archive on the owner's machine stays
the master of every photograph (`D-077`). After any session that adds
real content, the database and the `originals` folder are exported by
hand to the owner's machine; the steps are written into the exercise
sheet. Where off-host backups will go is still the owner's to decide.

## 6. Getting ready for Cornelia

In this order, each ticked off on the
[facilitator's sheet](guide/usability-exercise.md#before-the-session):

1. The owner's account is made on the server with the one-time command;
   he signs in and sets up his second step.
2. The password rules for staging are looked at again
   ([usability-observations.md](usability-observations.md#for-the-staging-and-usability-review)).
3. He invites Cornelia as an administrator. She accepts on her own
   laptop and enrols a passkey there (`D-106`); whether she also has a
   second way in is noted.
4. A few pieces are put on the site, and one of hers moved to the trash,
   for the tasks that need them.
5. The checks in [section 8](#8-checks-on-staging-before-the-exercise)
   pass.
6. The exercise. Then the export of section 5. Then the fixes it calls
   for.

## 7. What the hosting checks must settle first

From [hosting-verification.md](hosting-verification.md); the owner is
running these separately.

| Row    | Question                                                | What it decides here                        |
| ------ | ------------------------------------------------------- | ------------------------------------------- |
| 2 – 4  | PHP 8.4, the extensions, WebP                           | Whether the application runs at all         |
| 5, D1  | MariaDB version, the binary log's format                | Whether `D-118` and `D-157` are in force    |
| 6 – 8  | Upload size, memory, time                               | Whether her photographs can be added        |
| 9      | Cron each minute                                        | Photograph sizes, mail, clean-up            |
| 10     | SSH with a key, `rsync`, `php` on the command line      | The deploy                                  |
| 11, 12 | Serving only `public/`; symbolic links                  | The layout of a release (section 3)         |
| 13, 14 | The subdomain, its certificate, password protection     | The address and the access boundary         |
| 18     | Outbound mail                                           | Invitations and resets                      |
| 23     | Whether the application sees each visitor's own address | Sign-in and Contact limits; trusted proxies |

## 8. Checks on staging before the exercise

Each is small and can be undone; each result is written into
hosting-verification.md under "Observed".

- Without the staging password, no address answers with anything of the
  application: the home page, a photograph's address, `/studio`,
  `/up`, `/sitemap.xml`.
- `robots.txt` turns every crawler away.
- `php artisan site:check-mail` ends with "Nothing wrong was found": the
  emails come from a real address on the site's domain with a real name
  (not the framework's `hello@example.com` or "Laravel"), the mailer
  sends them (one `config/mail.php` defines, whose transport is not `log`
  or `array`, and which for SMTP names the provider's server, not this
  machine or Mailpit), and replies have somewhere to go (a contact email
  that is not an example address while the shop or commissions are on).
  Run again after any change of mail settings, and before the live site
  sends its first customer email. On the live site, an owner's or
  administrator's Home says so while the host's mail settings would fail
  it. It does not fail on `MAIL_ONLY_TO`, which staging sets on purpose;
  it prints a line while it is set, and the live site must not have it
  (owner's question: whether it should fail there).
- `MAIL_ONLY_TO` is set. An invitation and a password reset arrive at an
  address on the list; mail to any other address is not sent, and the
  log says so without the address. An owner sees the line about listed
  addresses at the top of the studio, and inviting an address that is not
  on the list says the email was not sent.
- A 25 MB photograph and a 60-megapixel sample are added and their sizes
  made within the limits; the untouched original is on the private disk
  and has no public address.
- Cron fires each minute; a run that makes sizes finishes inside the
  host's time limit.
- The database answers the query in check D1; the application's log has
  no warning about its isolation level.
- Two sign-ins from two connections are counted separately (row 23).
- Sections D and E of hosting-verification.md.
- A deploy, and a roll-back.

## 8a. Stripe in test mode on staging (draft; needs the owner's approval)

Nothing here is done or approved. The Stripe gateway is written from
Stripe's documentation and is unverified against Stripe
([stripe.md](stripe.md)). Staging is where it is to be verified, in
Stripe's test mode only. Because staging runs with `APP_ENV=production`,
the application's validation accepts a matching Stripe key and configured
mode regardless of the hostname. The proposed deployment preflight must
enforce the staging target's test-only policy independently.

In order:

1. The owner approves using a Stripe sandbox for staging, and says whose
   account it is. The account is in the end to be Cornelia's or her
   business's (`D-170`); nobody makes one on her behalf. A separate
   sandbox for the checks, moved or made again later, is one way; that is
   his to choose.
2. Hosting check D12 passes on staging: Stripe reached, the clock right,
   and `POST /payments/stripe/messages` let through the host's password
   protection unchanged.
3. In the staging configuration in Doppler, and nowhere else: a test-mode
   restricted key as `STRIPE_SECRET`, `STRIPE_MODE=test`, and the test
   endpoint's signing secret as `STRIPE_WEBHOOK_SECRET`. Before enabling
   the shop, check that the effective mode and key are both for testing.
4. The test endpoint is made in the sandbox as stripe.md, section 6, has
   it: the staging address, Snapshot payloads, API version
   `2026-11-18.endive`, and the listed events only.
5. `php artisan shop:check-gateway` on staging ends with "Nothing wrong
   was found".
6. The checklist of stripe.md, section 7, is run with Stripe's test cards
   and made-up buyers, and each result is written into its section 8.
   Mail stays limited to the listed addresses (section 4 above), so a
   test buyer's email address must be on the list or her emails are not
   sent.
7. Only when every item has a recorded result is the Stripe gateway
   described as verified in test mode. Live payments remain a separate
   decision.

## 9. For the owner to approve or decide

1. This plan, once the checks are in and it is finished.
2. The address `staging.corneliahull.com`, and making the subdomain.
3. The CI deployment credentials if used, and that a Doppler service
   token is acceptable in the current workplace (`D-078`).
4. The addresses on the mail list.
5. Where the hand-made exports are kept.
6. Which exact candidate commit is deployed for UAT.
7. Section 8a: whether and when Stripe's test mode is used on staging,
   with whose sandbox, and letting the one webhook address through the
   password protection.
