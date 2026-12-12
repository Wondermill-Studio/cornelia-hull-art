# Database connections: efficiency and resilience

The owner's assignment of 12 December ("Hostinger Findings — Database
Efficiency and Deployment Continuation"), after the hosting investigation
found that the account may open only **about 20 new database connections
a second**, for every process together. Beyond that, connecting fails at
once with `[2002] Operation not permitted` for about a second
([hosting verification](../hosting-verification.md#observed-on-the-account-11-december-2026)).
That is separate from the 75 connections that may be open at once.

What follows keeps four quantities apart: **SQL queries**, **database
connections**, **HTTP requests that reach PHP**, and **how fast
connections are opened**. Only the last meets the host's limit. Each PHP
request that touches the database opens exactly one connection, and so
the number of connections is the number of such requests.

## 1. Baseline (12 December, before any change)

Measured on the browser-testing instance (`e2e-app`), with a wrapper
around the database connector counting every connection and query, cross
-checked against MariaDB's own per-user count (71 connections, 71
requests). Thirty synthetic pieces with covers; Chromium, headless. No
real artwork.

| Case                                              | PHP requests | Queries | Connections | Most connections in one second |
| ------------------------------------------------- | ------------ | ------- | ----------- | ------------------------------ |
| Studio artwork list, desktop 1440×900, cold cache | 31           | 667     | 31          | **24**                         |
| The same on a phone (Pixel 7)                     | 31           | 672     | 31          | **24**                         |
| The same reloaded within 10 minutes               | 1            | 28      | 1           | 1                              |
| 30 thumbnails asked for at once (as over HTTP/2)  | 30           | 829     | 30          | **26**                         |
| Home, gallery, artwork, made to order (each)      | 1            | 12–42   | 1           | 1                              |

What it shows:

- **The Studio artwork list is the burst.** The page itself is one request
  and 28 queries, with nothing repeated per piece. Each of its 30 covers
  is a private picture served by PHP through the whole Studio stack. All 30
  are fetched although only 4 are on the first screen of a desktop and 1 on
  a phone. Over HTTP/2, which LiteSpeed speaks, they would start together.
- **One thumbnail costs 12 queries** when nothing waits: 10 for the
  session, the user and permissions, the same for all 30, and 2 for the
  piece and the photograph. The session is read and written again, which
  also makes the thumbnail the session's "previous address".
- **Requests of one session run one at a time** (`config/session.php`,
  `block`, a deliberate guard: App\Http\Middleware\StartSession). The
  thumbnails queue for that turn and poll for it every 50 ms, two queries
  each time: most of the 667 queries are that waiting. The queueing also
  spreads the connections out a little, by accident.
- **Public pictures never reach PHP.** They are plain files. Each public
  page is one request and one connection. Home read the featured pieces
  twice (its own section and the link-preview picture), 5 queries.
- **Photo jobs** hold one connection per worker run, not per job, and the
  longest time without the database was 1.4 s on this machine.
- **The database cache store is security machinery, not content caching.**
  It holds the session turns, the permission cache, the sign-in and mail
  allowances (`App\Security\Allowance`, which relies on its atomic add and
  increment), the rate limiters, and the photo and scheduler locks.
  Revoking someone's access ends their sessions by deleting rows of the
  `sessions` table, so sessions must stay in the database.

The scripts and raw logs were kept outside the repository.

## 2. Classification

**1. Generally beneficial**: fewer requests, queries or repeated work
anywhere it runs.
**2. Environment-specific**: needed for this host, set by configuration,
harmless elsewhere.
**3. Compromises**: would cost performance, function or maintainability
elsewhere, or weaken a guarantee.

| Change                                                                        | Class | Effect on the limit                                                                                     | State                                                                |
| ----------------------------------------------------------------------------- | ----- | ------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| Covers of the Studio artwork list asked for only near the screen              | 1     | A cold view: 7 requests on a desktop, 3 on a phone, not 31; scrolling peaks at 14–16 a second           | **Done**                                                             |
| Versioned private picture addresses (`?v=` when the sizes were made)          | 1     | None by itself; sizes made again are never shown stale from the cache, and it makes longer caching safe | **Done**                                                             |
| Home reads the featured pieces once                                           | 1     | None (5 queries fewer on one connection)                                                                | **Done**                                                             |
| Bounded, jittered retry of that one refusal on connecting                     | 2     | A refused connection waits up to 2 s instead of failing the request                                     | **Done**; `DB_CONNECT_RETRY_MS`, 0 turns it off                      |
| A private picture read with the session but without its turn, write or cookie | 1     | None on connections; 4 queries fewer each, all reads, and no waiting                                    | **Done** (4.1, `D-288`)                                              |
| The permission cache read once per studio request, not twice                  | 1     | None on connections; 1 query fewer on every studio request                                              | **Done** (`D-288`)                                                   |
| Longer private browser caching of versioned pictures                          | 1     | Pictures seen before cost nothing for longer                                                            | **Not changed**; options in 4.2                                      |
| Pictures served without the database (signed, short-lived addresses)          | 3     | Thumbnails need no connection at all                                                                    | **Proposed** (4.3); weakens revocation                               |
| Persistent database connections                                               | 2/3   | Each PHP worker keeps one connection                                                                    | **Not recommended** (4.4)                                            |
| File cache or file sessions                                                   | 3     | Fewer queries, not fewer connections                                                                    | **Not recommended**: breaks revocation and the allowances' atomicity |
| Server rendering                                                              | —     | None                                                                                                    | Not used for this (`D-282`)                                          |

## 3. What was built

- **Covers near the screen.** The Studio's artwork list asks for a
  cover's picture only once its row is within 200 px of the screen
  (`resources/js/hooks/use-near-viewport.ts`), and keeps `loading="lazy"`.
  The browser's own lazy loading alone was tried first and was not enough
  on a desktop (below). The editor's photo tiles already load lazily.
- **Versioned addresses.** `Photograph::sizeRouteParameters()` adds `v`,
  the time the sizes were made, to every private size address (the photo
  field, the artwork and series lists, a page's pictures, an order's
  picture). The route ignores it; the address changes when the sizes are
  made again.
- **Home** reads the featured pieces once and hands the first to the
  link-preview picture.
- **The retry** (`App\Database\RetryingMariaDbConnector`, bound as
  Laravel's MariaDB connector). Only when _establishing_ a connection
  fails with exactly HY000, 2002, "Operation not permitted": waits of up
  to 50 ms, then doubling to at most 1 s, each a random time below that
  ceiling (full jitter), for at most 2 s in all, then the first refusal is
  rethrown unchanged. A statement is never retried. Inside a transaction
  Laravel never reconnects, so nothing with an uncertain outcome is
  repeated. Each connection that needed retries logs one warning, without
  credentials. Settings: `DB_CONNECT_RETRY_MS` (2000; 0 turns it off),
  `DB_CONNECT_RETRY_BASE_MS` (50), `DB_CONNECT_RETRY_MAX_DELAY_MS` (1000).
  Details and tests: [host-matched database](../host-matched-database.md#connection-retry).

### Measured after (12 December)

The same harness, instance and 30 synthetic pieces; every count matched
MariaDB's own. No connection was refused, so the retry never acted.

| Case                                             | Before: requests / connections / most in 1 s | `loading="lazy"` alone | Near the screen (built)                  |
| ------------------------------------------------ | -------------------------------------------- | ---------------------- | ---------------------------------------- |
| Desktop 1440×900, cold                           | 31 / 31 / 24                                 | 29 / 29 / 28           | **7 / 7 / 7**                            |
| Phone (Pixel 7), cold                            | 31 / 31 / 24                                 | 18 / 18 / 18           | **3 / 3 / 3**                            |
| Desktop, scrolling steadily to the bottom in 2 s | (all loaded at once)                         | +2                     | +24, at most **14** in 1 s               |
| Phone, scrolling steadily to the bottom          | (all loaded at once)                         | —                      | +28, at most **16** in 1 s               |
| Desktop, jumping straight to the bottom          | —                                            | —                      | +8; rows passed over are never asked for |
| Home page queries                                | 42                                           | 37                     | 37                                       |

The browser's own lazy loading counts anything within about 1,250 px of
a desktop screen as near, which on this list is nearly all of it, hence
the second step. The covers keep their boxes (no layout shift), and the
list was checked in the browser after scrolling, a search and going back,
with no console errors. Each picture still costs its 12 queries and its
turn of the session (4.1). A fast, steady scroll stays under the host's
limit on its own; a second tab or person at the same moment could pass
it, which is what the retry is for.

## 4. For the owner's review

### 4.1 Private pictures without the session's turn (built, `D-288`)

Approved by the owner on 12 December. The six private file routes (a
photograph's sizes and its source download, for pieces, series and pages;
`StartSession::READ_ONLY_ROUTES`, held to PhotoController's file routes by
a test) read the session as it stands. They take no turn, collect no
garbage, record no "previous address", write nothing back and send no
cookie (`App\Http\Middleware\StartSession`, change 5). Everything that
decides access is still read from the database on every picture: the
session row, the person, whether she is disabled, her second factor, her
roles and permissions, the piece and the photograph.

How each case behaves (each is a test in
`tests/Feature/Photos/PicturesOnlyReadTheSessionTest.php`, with sessions
stored and found from their cookie as in production):

| Case                                                | Behaviour                                                                                                                                                                                                                         |
| --------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| A page of the same browser holds the session's turn | The picture is served at once, without waiting; the session row is unchanged                                                                                                                                                      |
| Signed out (the session ended)                      | Refused (the way to sign in, or 401 in JSON); no session made or brought back                                                                                                                                                     |
| Signing out at the same moment                      | A picture that read the session just before the sign-out ended it is served, as it would have been had it arrived a moment earlier; any later one is refused. Nothing it does can bring the session back, since it never writes   |
| Session expired                                     | Refused, and not extended: pictures no longer count as activity, so only pages keep a session alive                                                                                                                               |
| Session replaced (signing in again)                 | The old cookie is refused. No cookie is sent back, so a late picture can never put the old session's cookie over the new one (what the turn guards against for other requests)                                                    |
| Account disabled                                    | Refused, and signed out for that request only, writing nothing; her next page signs her out and ends the session, as before                                                                                                       |
| Permission removed                                  | Refused (403) on the next picture                                                                                                                                                                                                 |
| Form token (`XSRF-TOKEN`)                           | Never sent with a picture. Before, a picture sent the token it had read, which could overwrite a newer one set by a page in between                                                                                               |
| "Remember me" cookie                                | Not read on these routes: signing in from it would replace the session, which they may not write. (The site offers no "remember me" today; this is a guard.) A picture with only that cookie is refused and no session is started |
| Every other studio request                          | Unchanged: it takes its turn and writes its session (tested)                                                                                                                                                                      |

**Measured in the suite** (database session and cache): one picture went
from 10 queries to 6, all reads (the session, the person, her permissions
and roles, the piece, the photograph). On a running site add one read of
the permission cache; before, there were two (below). Connections are
unchanged: one per picture, as before. Without the turn's accidental
spacing, the pictures of one page may now arrive closer together; the
lazy loading of section 3 is what spaces them.

**Measured on a running instance** (the browser-testing instance, the
harness of section 1, 30 synthetic pieces, cold browser cache; at
`197d20a`). "Requests" are those reaching PHP.

| Case                                                                            | Before `D-288`                     | After              |
| ------------------------------------------------------------------------------- | ---------------------------------- | ------------------ |
| One picture: queries (reads / writes)                                           | 12 (9 / 3), up to 20 while waiting | **7 (7 / 0)**      |
| One picture: connections, cookies sent                                          | 1; the session's and `XSRF-TOKEN`  | **1; none**        |
| Desktop, scrolling to the bottom: picture queries                               | 288, 72 of them writes             | **168, no writes** |
| Phone, scrolling to the bottom: picture queries                                 | 352, 100 of them writes            | **196, no writes** |
| Requests / connections / most in 1 s (desktop cold, scroll; phone cold, scroll) | 7/7/7; +24/24/14; 3/3/3; +28/28/16 | the same           |
| Median time of a picture                                                        | 49–177 ms                          | 30–65 ms           |

The seven: the session, the person, the permission cache (one read),
her permissions and roles, the piece, the photograph. The list page
still sets its cookies. Signing out in another tab: the next picture is
refused after one read of the session, with no cookie. A refused
picture's `<img>` follows the way to the sign-in page, which is a second
request that does take the session's turn; this was so before and is
left as it is (it happens only after a sign-out or an expiry).

**Found on the way: the permission cache was read twice.** The package
behind roles and permissions empties what it has loaded the first time
Laravel's Gate is resolved. A studio request resolved the Gate only at
its second check (`PermissionMiddleware`), after `EnsureCanUseStudio` had
loaded the permissions, so every studio request, picture or page, read
the permission cache twice. The application now resolves the Gate as it
boots (`AppServiceProvider`), and the cache is read once. A general
improvement (class 1).

### 4.2 Browser caching of private pictures (unchanged; for the owner)

**What is sent today:**

| Address                                   | `Cache-Control`         | Validator | Meaning                                                                                                       |
| ----------------------------------------- | ----------------------- | --------- | ------------------------------------------------------------------------------------------------------------- |
| A private size (thumbnail, gallery, full) | `private, max-age=600`  | None      | The browser may reuse it for 10 minutes; shared caches must not keep it. After that it is fetched whole again |
| A source photograph (download)            | `private, no-store`     | None      | Never written to the browser's cache                                                                          |
| Photo JSON, studio pages                  | `no-store` / `no-cache` | —         | Not reused                                                                                                    |

Each response is also marked `same-origin` only, `nosniff` and sandboxed.
One point is easy to miss: `max-age` decides how long a stored copy may
be used without asking, **not how long it is kept**. A browser may keep
a private picture on disk after it is stale and after she signs out,
until it needs the space. Only `no-store` prevents that.

**The alternatives:**

| Option                                                                                 | Performance                                                                                                                                             | Privacy                                                                                                                                                                                                                |
| -------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **A. Keep 10 minutes** (today)                                                         | Within 10 minutes a picture seen before costs nothing; after that a full request, connection and file                                                   | Stored in that browser; unusable by anyone else; may outlive the sign-out on disk                                                                                                                                      |
| B. Add a validator (`ETag`), `private, no-cache`                                       | Every view still reaches PHP (a connection, the session and permission reads) but answers "not modified" without the file: saves bytes, not connections | As A, and every view is checked against her current access                                                                                                                                                             |
| C. A day, or a year `immutable` (safe from staleness now that addresses are versioned) | Pictures seen before cost nothing for that long: the largest saving on revisits and on scrolling back                                                   | As A for longer. Revoking access does not remove what that browser already holds. Can be paired with `Clear-Site-Data: "cache"` at sign-out (removes the site's cached files, public ones too; browser support varies) |
| D. `private, no-store`                                                                 | Every view is a request, a connection and the file again, scrolling back included: the opposite of what the host's limit needs                          | Nothing written to the browser's cache                                                                                                                                                                                 |

**Recommendation:** keep A until staging shows how she uses the studio.
If revisits turn out to matter for the limit, C at one day with
`Clear-Site-Data` at sign-out is the natural next step; D only if
pictures must never touch the disk of a shared computer. Nothing was
changed, as the owner asked.

### 4.3 Pictures without the database

A thumbnail address signed with the application key, valid for a few
minutes and tied to the person, could be served by a small route that
checks the signature and reads the file, with no session and no
database: no connection at all. But it could not notice that the person
signed out or was removed until the address expired, and anyone given the
address could open it until then. Today a cached picture already
outlives a sign-out in that browser (4.2), but no one else can use it.
**Not recommended now**: the measured gain is covered by 4.1 and lazy
loading, and it weakens revocation.

### 4.4 Persistent connections

LiteSpeed keeps PHP processes alive between requests, so persistent PDO
connections would cut new connections sharply. But the host closes a
connection idle for 20 seconds, so many would be found dead; a
connection's session settings and any open transaction would carry into
the next request; and up to 60 PHP workers plus cron would come close to
the 75 connections allowed. **Not recommended** without evidence from the
host that the limit is still met after the changes above.

## 5. What is still unknown

- Whether the Studio list meets the limit through the web on the host at
  all, before or after these changes (the hosting report's open question
  1). The staging installation will show it, and the retry's warnings
  will be in its log.
- Whether the host counts refused attempts against its limit; if it does,
  retries would keep it shut longer.
- The host's limit could not be reproduced locally: a netfilter rate limit
  delays a connection rather than refusing it, and the host refuses
  socket connections too, which netfilter never sees. The tests inject the
  refusal instead.

## 6. The application's existing cache

Asked for by the owner on 12 December: what is cached already, where,
how it is invalidated, and whether reading it opens a connection.

**Where.** One cache store, `database` (`CACHE_STORE`), in the `cache`
and `cache_locks` tables, on the application's own database connection
(`DB_CACHE_CONNECTION` and `DB_CACHE_LOCK_CONNECTION` unset). Every
cache read or write is therefore one query on the connection the request
already has: **reading the cache never opens a second connection**, but
it never saves one either. Expired rows are removed daily
(`PruneExpiredCache`, routes/console.php). Laravel's configuration,
route, event and view caches are files, built on the target when a
release is activated (`optimize`), with no database; PHP's OPcache holds compiled code.

**What it holds.** Nothing of the site's content: there is no
`Cache::remember` anywhere in the application. The store is machinery
for coordination and security:

| Held                                                                                              | Lifetime and invalidation                                                                                 | Why it must stay in the database                                                               |
| ------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------- |
| The session's turn (`session:<id>` locks) and "session replaced" markers                          | While a request runs (at most 30 s); markers 60 s                                                         | Shared by every PHP process; must be atomic                                                    |
| Roles and permissions (`spatie.permission.cache`)                                                 | 24 h; forgotten whenever a role or permission changes (`StudioRoles`, and the package's own model events) | A file copy per server would let a removed permission linger                                   |
| Sign-in, code, mail and quote allowances (`App\Security\Allowance`), rate limiters, "noted" flags | Their window (a minute to an hour)                                                                        | `Allowance` relies on the store's atomic add and increment, which the file store does not give |
| Locks: a photograph's upload, photo and thumbnail jobs (`WithoutOverlapping`), scheduled commands | Until released, or their expiry                                                                           | Web, queue and cron must see the same lock                                                     |

Sessions themselves are in the `sessions` table, not the cache: ending
someone's access deletes their rows there.

**Inexpensive opportunities, looked at:**

- **The permission cache was read twice per studio request.** Fixed
  (4.1, `D-288`): one query fewer on every studio request.
- **A public page's frame** (the published pages for the menu, whether
  any series is published, the counts per category and subject) is 3 to
  5 small queries on every public page. Kept as one cache entry it would
  save about 3 queries, but not a connection, and it would need clearing
  on every publish, withdraw, trash and category change. A missed
  clearing would show a withdrawn page's title in the menu until it
  expired. **Not recommended**: little gain, and a new way to show what
  she has withdrawn.
- **The site settings** are one query; cached in this store they would
  still be one query.

Because the cache lives in the database, caching can only turn several
queries into one; it cannot reduce connections, which is what the host
limits. A store outside the database (APCu, a file store) would avoid the
queries, but APCu is not established on the host, a per-process or
per-server copy weakens revocation, and the file store breaks the
allowances' atomicity. Neither is proposed.

**Observed, not proposed:** a public visitor's first page starts a
session, so every first visit (a search engine's included) writes a
`sessions` row and takes the session's turn: 4 of the gallery's 25
queries. Changing that touches the cart, the form tokens and the theme
cookie, so it is left for a later review if staging shows it matters.
