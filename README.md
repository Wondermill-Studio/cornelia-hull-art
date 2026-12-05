# Cornelia Hull Art

The website for painter Cornelia Hull: a themed public gallery and shop, and a
studio (admin) where she manages listings, pages and orders.

Laravel 13 (PHP 8.4), Inertia 3 + React 19 + TypeScript, Tailwind v4 with
shadcn/ui, MariaDB. Hosted on Hostinger shared hosting. The
[project plan](https://claude.ai/artifact/TuXBG5x4kYW9iDxhMmWxkS) covers scope,
phases and decisions.

## Quick start

Needs rootless Podman with a compose provider, the Doppler CLI and `make`.
See [docs/development.md](docs/development.md) for the full list and why.

```sh
doppler login          # once per machine
doppler setup          # once per checkout; reads doppler.yaml
make up                # builds the dev image on first run, then starts the stack
```

| What       | Where                              |
| ---------- | ---------------------------------- |
| Site       | http://corneliahull.localhost:8000 |
| Mail inbox | http://corneliahull.localhost:8025 |
| Vite (HMR) | http://corneliahull.localhost:5173 |
| MariaDB    | 127.0.0.1:3306                     |

`make help` lists every target. `make ci` runs what CI runs.

## Documentation

- [Project brief](docs/project-brief.md): goals, design, decisions, state
- [Development environment](docs/development.md)
- [Secrets and Doppler](docs/secrets.md)
- [Architecture](docs/architecture.md)
- [Theming](docs/theming.md)
- [Public-site components](docs/components.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)

All rights reserved. Artwork and photographs are © Cornelia Hull.
