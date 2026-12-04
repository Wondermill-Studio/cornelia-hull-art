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
| PHP 8.4, Composer, Node 24   | Optional: run tests and linters without containers       | `make ci`; or use `make ci-container`         |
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

Ports bind to `127.0.0.1` only. Override them with `APP_PORT`, `VITE_PORT`,
`MAILPIT_UI_PORT` or `DB_FORWARD_PORT` if one is taken.

### Data

| Data                  | Where                                                |
| --------------------- | ---------------------------------------------------- |
| Database              | Podman volume `cornelia-hull-art-db-data`            |
| Uploads, logs, caches | `storage/` in the project                            |
| Dependencies          | `vendor/` and `node_modules/` in the project         |
| Tool caches           | `/tmp/home` inside each container; discarded with it |

`make down` keeps the database volume. To start from an empty database:
`make fresh`, or remove the volume with
`podman volume rm cornelia-hull-art-db-data` while the stack is down.

### File ownership

Containers run as their own root user, which rootless Podman maps to your
host user, so files they write into the project stay yours. Do not run the
stack with rootful Podman or Docker: those files would become root-owned.

### Storage link

`public/storage` is a relative link (`../storage/app/public`), created with
`php artisan storage:link --relative`. It resolves the same on the host, in
the container and on the production server, and it is not committed.

## Running without containers

`composer setup` then `composer dev` runs the app with SQLite from `.env`.
Tests always use in-memory SQLite (`phpunit.xml`).

## Troubleshooting

- **`podman compose` cannot reach podman**: start the socket,
  `systemctl --user start podman.socket`.
- **`unauthorized` while building the image**: build with `make image`, not
  `podman compose build`. The compose provider can forward stale Docker
  Desktop credentials.
- **A service keeps exiting**: `make logs`. `app` stops on purpose when
  dependency install or migration fails.
- **PHPStan fails with "Unable to load dynamic library ... phpstan_turbo"**:
  the host PHP is a static build that cannot load extensions. Use
  `make ci-container`, which runs the checks in the dev image.
