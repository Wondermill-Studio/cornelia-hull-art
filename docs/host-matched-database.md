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

## What this does not show

- **The host's real grants and rules.** Here the user has every privilege
  on its own database. On the host, experiment 2 of the hosting
  investigation (11 December, in a throwaway database) found the same
  grant, and the shop's generated columns, CHECK rules, foreign keys and
  locking behaving as required, and a dump restored exactly.
- **The host's limit on new connections** (about 20 a second for the
  whole account, then refused for about a second). Not reproduced here;
  see [hosting verification](hosting-verification.md#observed-on-the-account-11-december-2026).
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
