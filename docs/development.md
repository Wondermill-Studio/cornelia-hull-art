# Development environment

Everything the project needs lives in this directory. The dev stack runs in
rootless Podman containers; secrets come from Doppler at start-up.

## Host requirements

These are the only things installed outside the project. Anything added to
this list must be agreed before it is installed.

| Tool                         | Why                                                      | Notes                                         |
| ---------------------------- | -------------------------------------------------------- | --------------------------------------------- |
| Podman 5, rootless           | Runs the containers                                      | Must be rootless; see "File ownership"        |
| A compose provider           | `podman compose` delegates to it                         | `docker-compose` v2 or `podman-compose`       |
| `podman.socket` user service | The `docker-compose` provider talks to Podman through it | `systemctl --user enable --now podman.socket` |
| Doppler CLI                  | Injects secrets                                          | `doppler login`, then `doppler setup` here    |
| `make`                       | Task runner                                              |                                               |
| lefthook                     | Optional: git hooks                                      | `make hooks`                                  |

`make doctor` checks the required ones and changes nothing.

Not required: `aardvark-dns`. Podman needs it for container-name DNS, so the
stack is built to work without it (see "Networking").

## Services

`make up` starts six containers defined in `compose.yaml`:

| Service     | Role                                                                            |
| ----------- | ------------------------------------------------------------------------------- |
| `db`        | MariaDB 11; also owns the shared network namespace and published ports          |
| `app`       | `php artisan serve`; installs dependencies, links storage and migrates on start |
| `vite`      | Vite dev server with hot reload                                                 |
| `queue`     | `php artisan queue:work`                                                        |
| `scheduler` | `php artisan schedule:work`                                                     |
| `mailpit`   | Catches all outgoing mail                                                       |

`app`, `vite`, `queue` and `scheduler` share one image, built by `make image`
from `containers/app/`. Rebuild it after changing anything in that folder.

Behind the Compose profile `browser`, and so never started by `make up`, are
the browser tests' own services. `make e2e`, `make e2e-gate` and
`make screenshots` start them; `make up` and `make down` remove them. See
[browser-testing.md](browser-testing.md).

| Service         | Role                                                                                 |
| --------------- | ------------------------------------------------------------------------------------ |
| `e2e-app`       | The browser-testing instance, port 8100; same image, isolated data and configuration |
| `e2e-queue`     | Its queue worker                                                                     |
| `e2e-scheduler` | Its scheduler                                                                        |
| `e2e-mail`      | Its own Mailpit, reachable inside the stack only                                     |
| `browser`       | Playwright and Chromium; runs the tests against `e2e-app`                            |

### Start-up

`containers/app/entrypoint.sh` prepares the project in the `app` service only:
install Composer and npm dependencies if missing, create the storage link,
run migrations. Each step is safe to repeat. If a step fails the container
stops and the error is in `make logs`; nothing is skipped silently. The other
services wait for `app` to report healthy.

### Networking

All services share the `db` container's network namespace, like a Podman pod.
They reach each other on `127.0.0.1` (`DB_HOST`, `MAIL_HOST`), and every
published port is declared on `db`. No project network is created.

The site's address is `http://corneliahull.localhost:8000`. Names ending in
`.localhost` resolve to the local machine on their own, in WSL and in
Windows browsers alike, so no hosts-file entry is needed. `APP_URL` (Doppler)
and the Vite dev server both use this name; plain `localhost:8000` still
answers but generated links point at the name.

Ports bind to `127.0.0.1` only. Override them with `APP_PORT`, `VITE_PORT`,
`MAILPIT_UI_PORT`, `DB_FORWARD_PORT` or `E2E_PORT` (the browser-testing
instance, `http://localhost:8100`) if one is taken.

### Data

| Data                                   | Where                                                                    |
| -------------------------------------- | ------------------------------------------------------------------------ |
| Database                               | Podman volume `cornelia-hull-art-db-data`                                |
| Uploads, logs, caches                  | `storage/` in the project                                                |
| Browser-testing instance: storage, key | Podman volume `cornelia-hull-art-e2e-storage`, mounted as its `storage/` |
| Browser test output                    | `storage/app/browser/` in the project                                    |
| Dependencies                           | `vendor/` and `node_modules/` in the project                             |
| Tool caches                            | `/tmp/home` inside each container; discarded with it                     |

`make down` keeps both volumes. To start from an empty database:
`make fresh`, or remove the volume with
`podman volume rm cornelia-hull-art-db-data` while the stack is down. The
browser-testing volume needs no care: every browser test run empties it.

### File ownership

Containers run as their own root user, which rootless Podman maps to your
host user, so files they write into the project stay yours. Do not run the
stack with rootful Podman or Docker: those files would become root-owned.

### Storage link

`public/storage` is a relative link (`../storage/app/public`), created with
`php artisan storage:link --relative`. It resolves the same on the host, in
the container and on the production server, and it is not committed.

## Database

MariaDB everywhere, to match Hostinger: the dev stack, the tests and CI all
use the `mariadb:11` image. SQLite is not used.

| Database            | Used by                                                                                                                                         |
| ------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `cornelia`          | The dev site                                                                                                                                    |
| `cornelia_test`     | PHP tests; created by `make test`, wiped on every test run                                                                                      |
| `cornelia_e2e_test` | The browser-testing instance; created by `make e2e`, wiped and reseeded on every run. Its account, `cornelia_e2e`, can reach this database only |

`phpunit.xml` forces the test database and `tests/TestCase.php` refuses to
run against any database whose name does not end in `_test`, so tests cannot
touch dev data. The browser-testing instance applies the same rule in code
at every start and before every reset (see
[browser-testing.md](browser-testing.md#safety-checks)).

## Accounts

No account is ever seeded. Roles and permissions are created by
`php artisan db:seed` (safe to repeat). The first owner is created by hand:

```sh
make shell
php artisan studio:create-owner
```

It asks for a name, an email and a password, and refuses to run without a
terminal. Everyone else is invited from the studio.

## Checks

`make test`, `make lint`, `make types` and `make ci` run inside the `app`
container, so the stack must be up. No host PHP or Node is needed.

## Troubleshooting

- **`podman compose` cannot reach podman**: start the socket,
  `systemctl --user start podman.socket`.
- **`unauthorized` while building the image**: build with `make image`, not
  `podman compose build`. The compose provider can forward stale Docker
  Desktop credentials.
- **A service keeps exiting**: `make logs`. `app` stops on purpose when
  dependency install or migration fails.
