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
| A private picture read with the session but without its turn, write or cookie | 1     | None on connections; about 4 queries fewer each and no waiting                                          | **Proposed** (4.1)                                                   |
| Longer private browser caching of versioned pictures                          | 1     | Pictures seen before cost nothing for longer                                                            | **Proposed** (4.2)                                                   |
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

### 4.1 Private pictures without the session's turn

A picture request only reads who is signed in. It could read the session
without waiting for the session's turn, without writing it back, and
without sending a cookie: about 4 queries fewer per picture, none of the
waiting, and no picture recorded as the "previous address". It changes
how sessions are handled on three routes, and the turn exists for a
reason (a request that sends an old session's cookie after a sign-in
undoes the sign-in), so it needs care and tests: no cookie may be sent,
and an ended or replaced session must still be refused. It would not
reduce connections, and without the turn's accidental spacing the
pictures would arrive closer together. **Recommended**, as a general
improvement, once reviewed.

### 4.2 Longer browser caching of private pictures

Private pictures are cached by the browser for 10 minutes today, with no
validator, so after that each is fetched whole again. With versioned
addresses, a longer life (a day, or a year marked `immutable`) is safe
from staleness, and pictures seen before would cost nothing at all. The
trade-off is privacy on a shared computer: the pictures stay in that
browser's cache after she signs out. Sending `Clear-Site-Data: "cache"`
when she signs out would remove them, at the cost of the public assets
too. **The owner's call**: how long a private picture may stay in a
browser.

### 4.3 Pictures without the database

A thumbnail address signed with the application key, valid for a few
minutes and tied to the person, could be served by a small route that
checks the signature and reads the file, with no session and no
database: no connection at all. But it could not notice that the person
signed out or was removed until the address expired, and anyone given the
address could open it until then. Today a cached picture already
outlives a sign-out by up to 10 minutes in that browser, but no one else
can use it. **Not recommended now**: the measured gain is covered by 4.1
and lazy loading, and it weakens revocation.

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
