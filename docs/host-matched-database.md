# The host-matched database

A disposable MariaDB set up like the database server on the Hostinger
account, for running the PHP tests against what the site will meet there.
The settings come from the hosting capability discovery of 11 December 2026
(MariaDB 12.3.4, idle connections closed after 20 seconds, READ COMMITTED,
`utf8mb4` forced by the server); development runs MariaDB 11.8 with the
defaults.

## What it is

The `hostdb` service in `compose.yaml`, behind its own profile, so `make up`
never starts it:

| Setting                  | Here                                                    | Host (discovery)                | Development                   |
| ------------------------ | ------------------------------------------------------- | ------------------------------- | ----------------------------- |
| Version                  | 12.3.4 (`mariadb:12.3.4` image)                         | 12.3.4                          | 11.8.10                       |
| `wait_timeout`           | 20 s                                                    | 20 s                            | 28,800 s                      |
| Transaction isolation    | READ COMMITTED                                          | READ COMMITTED                  | REPEATABLE READ               |
| Character set, collation | `utf8mb4`, `utf8mb4_unicode_ci`, forced on every client | the same, set by the server     | the same, as asked by Laravel |
| Connections per user     | 75                                                      | 75 (documented plan limit)      | unlimited                     |
| Binary log               | off                                                     | probably off (no setting found) | off                           |

It listens on `127.0.0.1:3307` inside the stack's shared network namespace
and keeps its data in memory (`tmpfs`): stopping it discards everything. It
has no volume and its own throwaway user (`hostdb`) and database
(`cornelia_test`, the only name the test suite and its worker processes
accept). The dev server, its volume and its databases are never touched.

## How to run it

```sh
make hostdb-check                    # start it if needed; print its version and settings
make hostdb-test                     # the whole PHP suite against it
make hostdb-test ARGS="--group=host-db"   # only the tests written for it (about 2 minutes)
make hostdb-down                     # stop it and discard its data
```

`make hostdb-test` passes `DB_PORT=3307`, the throwaway user and
`HOST_MATCHED_DB=1` to that one `php artisan test` run. The shop's
concurrency tests start separate PHP processes; they inherit the same
environment, so they use this server too.

## The tests written for it

`tests/Feature/HostMatched/HostMatchedDatabaseTest.php`, group `host-db`.
Skipped (before touching any database) unless `HOST_MATCHED_DB=1`, so
`make ci` is unchanged apart from five skips. They do not run inside
RefreshDatabase's transaction, because a connection in a transaction cannot
be reconnected; each test starts and ends with `migrate:fresh` instead, and
refuses to run unless it is connected to port 3307, database
`cornelia_test`, MariaDB 12.3.

| Test                                                        | Shows                                                                                                                                                                                                                                                                                            |
| ----------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| The server is configured like the host                      | Version, timeout, isolation, character set and collation (also for a client that asks for another), binary log                                                                                                                                                                                   |
| An idle connection is reconnected outside a transaction     | After 23 s idle the server has closed it; the next query succeeds on a new connection (Laravel reconnects on its own)                                                                                                                                                                            |
| An idle connection is reconnected when a transaction begins | `DB::transaction()` after 23 s idle begins on a new connection and commits                                                                                                                                                                                                                       |
| A transaction left idle fails and loses its work            | Inside a transaction Laravel does not reconnect: the next query fails with `2006 MySQL server has gone away`, the rollback throws PDO's own `PDOException` (2006), the transaction count is back at 0, the row written in it is gone (the server rolled it back), and the next query reconnects  |
| A photo job longer than the timeout still finishes          | An upload queues its sizes job in the **database** queue (as on the host); a worker (`queue:work --stop-when-empty`) runs it with the image work held 23 s first; the sizes are recorded, the job deletes itself from the queue, nothing fails, and the worker is on a new connection afterwards |

## Results (11 and 12 December 2026)

**The whole PHP suite passes on it: 2,252 tests**, the five written for it
included (903 s). In the ordinary run on the development server the same
suite passes with those five skipped.

The first full run had five failures, none of them in the application:

- **The photo job's test**: the queue worker it starts exited with code 12,
  its memory-limit exit, because by that point of a full run the test
  process is over the worker's default 128 MB. The test now gives the
  worker more memory.
- **Three of the shop's tests** asserted that the server's own isolation
  level is REPEATABLE READ, true in development and not on the host. They
  show the shop is safe where READ COMMITTED cannot be set, so they now set
  REPEATABLE READ for their own session and put it back afterwards
  (`ShopLockOrderTest`, `tests/Support/Shop/parallel-worker.php`). With
  only that check relaxed, the race they run also passed at READ
  COMMITTED: three of eight buyers got the three prints.
- **One Studio test** ran against code changed after the run began; it
  passes.

Seen along the way:

- After the idle timeout, a query fails with `2006 MySQL server has gone
  away` (not 4031) on 12.3 with `mysqlnd`, and the rollback after it throws
  PDO's own `PDOException`, not Laravel's `QueryException`.
- A client asking for `latin1` still gets `utf8mb4` and
  `utf8mb4_unicode_ci`. 12.3 has no `character_set_client_handshake`
  variable to read (error 1193), so that is the evidence for the setting.
- Two runs at once share the one test database and empty each other's
  tables, so `make hostdb-test` takes a lock and a second run waits.

## Connection retry

The account may open only about 20 new MariaDB connections a second, for
all its processes together. Beyond that, connecting fails at once with
`SQLSTATE[HY000] [2002] Operation not permitted`, and about a second later
it is accepted again
([hosting verification](hosting-verification.md#observed-on-the-account-11-december-2026)).
Laravel retries a failed connect once, at once, and only for errors it
counts as a lost connection; this one is not among them.

### What it does

`App\Database\RetryingMariaDbConnector`, bound as `db.connector.mariadb`
in `AppServiceProvider`, is Laravel's MariaDB connector with one method
wrapped, `createConnection()`, the step that opens the PDO connection.

- It retries **only that error**, matched exactly: SQLSTATE `HY000`,
  driver code 2002, message "Operation not permitted". A wrong password,
  an unknown host or a refused port fail as before. (Laravel's own
  connector still tries a second time, at once, for the errors on its
  lost-connection list, which include "Access denied" and a failed name
  lookup; that is unchanged.)
- It retries **only connecting**, never a statement. Laravel connects
  lazily, and when it finds a connection lost outside a transaction it
  reconnects through the same connector, so that reconnect gets the retry
  too. Inside a transaction Laravel does not reconnect at all, so nothing
  there is retried, and no write with an uncertain outcome is repeated.
- The waits grow exponentially with **full jitter**: before retry _n_ it
  waits a random time between none and `min(max_delay_ms, base_ms × 2^(n−1))`,
  so requests refused together come back spread out. It stops when the
  budget, counted from the first refusal, is spent, and then rethrows the
  first refusal unchanged.
- Where the error never happens it costs nothing: the connect runs inside
  a `try`, and nothing else is done.
- A connection that needed retries logs **one warning**, after the last
  attempt: the connection's name, the number of attempts, the time waited
  and spent, and the outcome (`connected`, `gave up`, or
  `failed otherwise` when a retry met a different error). No credentials, host or
  DSN. A request normally opens one connection, so that is one warning per
  request; a request that loses its connection and reconnects can log
  twice.

### Settings

In `config/database.php`, connection `mariadb`, key `connect_retry`:

| Setting        | Environment variable            | Default | Meaning                                       |
| -------------- | ------------------------------- | ------- | --------------------------------------------- |
| `budget_ms`    | `DB_CONNECT_RETRY_MS`           | 2000    | Total time for retrying; `0` turns it off     |
| `base_ms`      | `DB_CONNECT_RETRY_BASE_MS`      | 50      | Ceiling of the first wait; doubles each retry |
| `max_delay_ms` | `DB_CONNECT_RETRY_MAX_DELAY_MS` | 1000    | Largest ceiling for any one wait              |

None is a secret, and none needs setting on the host: the defaults are
meant for it.

### How it is tested

The server here has no limit on new connections, so the tests put the
host's error in front of the real connect:
`tests/Support/Database/RefusingMariaDbConnector.php`, the application's
connector with a refusal that throws the exact `PDOException` (SQLSTATE,
code, `errorInfo` and message). It refuses either the next _n_ attempts on
one connection, or, across processes, every attempt beyond a number in the
trailing second (a sliding window shared through a locked file). It
records every attempt and wait, and can record waits without sleeping
them.

`tests/Feature/Database/ConnectRetryTest.php` (runs everywhere, on a
second connection, `retry_probe`, so the default connection is left alone):

| Test                                                            | Shows                                                                                                                             |
| --------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------- |
| The application connects through the retrying connector         | The binding and the default budget                                                                                                |
| A refused connection is retried and then connects               | Three refusals, four attempts, three waits; one warning, with exactly the five fields above and no password                       |
| It gives up within the budget and rethrows the first refusal    | Budget 400 ms: gives up after 0.4 to 0.7 s, throws the very first `PDOException` (not a copy or a wrapper), one `gave up` warning |
| A budget of zero turns the retry off                            | One attempt, no wait, no warning                                                                                                  |
| A wrong password is not retried                                 | Error 1045; no wait, no warning (Laravel's own second try only)                                                                   |
| An unknown host is not retried                                  | Error 2002 `getaddrinfo`; no wait, no warning (Laravel's own second try only)                                                     |
| A lost connection outside a transaction reconnects with it      | The server closes the connection (`KILL`); the next query reconnects, refused twice and then connected, and runs                  |
| A query in a transaction after a lost connection is not retried | The same, in a transaction: the query fails as a lost connection, with no attempt to connect and no wait                          |
| The waits are jittered and spread                               | 100 connections refused 7 times: every wait under its ceiling; the first waits nearly all differ, spread across 0 to 50 ms        |

`tests/Feature/HostMatched/ConnectionBurstTest.php` (group `host-db`, so
only with `make hostdb-test`, and one more skip in `make ci`): 30 PHP
processes (`tests/Support/Database/connect-burst-worker.php`), started
together, each open one real connection to this server through the
sliding window, set to 20 a second. First with the retry off, then on.

```sh
make hostdb-test ARGS="--filter=ConnectionBurstTest"
```

### Results (12 December 2026)

`ConnectRetryTest`: 9 passed on the development server's `cornelia_test`
and on this server. `ConnectionBurstTest`: passed in the five runs on
this server since the workers warm up first:

| Run | Retry off: refused | Retry on: connected | Retried | Attempts in all | Slowest | Longest wait |
| --- | ------------------ | ------------------- | ------- | --------------- | ------- | ------------ |
| 1   | 10 of 30           | 30 of 30            | 10      | 91              | 1.692 s | 1.616 s      |
| 2   | 10 of 30           | 30 of 30            | 10      | 86              | 1.733 s | 1.596 s      |
| 3   | 10 of 30           | 30 of 30            | 10      | 84              | 1.434 s | 1.281 s      |
| 4   | 10 of 30           | 30 of 30            | 10      | 96              | 1.789 s | 1.722 s      |
| 5   | 10 of 30           | 30 of 30            | 10      | 91              | 1.802 s | 1.718 s      |

(The first run, before the workers were warmed up, is not in the table:
their connects spread over more than a second, so only 8 were refused.)

What the numbers say: against a window that stays shut for a second, a
refused request connects after 1 to 1.8 s, and the retrying ones took
about 7 attempts each on average. That is inside the 2-second budget, but
not by much. Whether the host also counts refused attempts against its limit is not
known; if it does, retries would keep it shut longer.

### Why the real limit is not reproduced here

The plan was a netfilter rule in the stack's network namespace, matching
only new TCP connections to port 3307. Tried first in a throwaway
container with its own network namespace and `NET_ADMIN` (not the
stack's), with these results:

- The WSL kernel (6.18) has the rate-limit matches (`nft limit`,
  `xt_limit`, `xt_hashlimit`) as modules, and none is loaded; loading one
  would change the host's kernel. A rule built only from what is built in
  (a set of at most 20 entries that expire after a second; a new
  connection is let through while it can be added, dropped otherwise) did
  limit new connections to 20 a second, and loaded no module
  (`/proc/modules` unchanged).
- **But dropping the connection's first packet does not give "Operation
  not permitted".** The 21st connection did not fail: it hung and then
  succeeded after 2.06 s: the dropped packet was simply sent again a
  second later (observed). Why: Linux's TCP code is understood to ignore
  that local send error while connecting; that was not checked here.
  Netfilter's other answer, a reject, would give "Connection refused" or
  "No route to host" (not tried).

So no netfilter rule found gives the host's error, and the work stopped
there: no rule was added to the stack, and there are no make targets for
one. It also means the host's limit is probably not a netfilter rule, as
was supposed: it refuses by Unix socket as well, which netfilter never
sees (an inference).

## What this does not show

- **The host's real grants and rules.** Here the user has every privilege
  on its own database. On the host, experiment 2 of the hosting
  investigation (11 December, in a throwaway database) found the same
  grant, and the shop's generated columns, CHECK rules, foreign keys and
  locking behaving as required, and a dump restored exactly.
- **The host's limit on new connections** (about 20 a second for the
  whole account, then refused for about a second). The server here has no
  such limit, and it could not be given one (see
  [connection retry](#connection-retry)); the tests put the host's error
  in front of the real connect instead.
- **Other server settings.** Only those the discovery read from the host's
  configuration file are matched. Buffer sizes, `max_allowed_packet`,
  `innodb_lock_wait_timeout`, SQL mode and the documented 120-second query
  limit are the image's defaults (the query limit was not reproduced: on
  the host it is described as a plan limit, not a server setting).
- **Load and the network.** One local server, no latency, no other
  tenants.
- **The web and cron processes.** The reconnection tests run in the test
  process and an in-process queue worker, not under LiteSpeed or the host's
  cron.
