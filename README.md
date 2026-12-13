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

`make help` lists every target. `make ci` runs what CI runs; `make e2e` runs
the browser tests.

## Documentation

Start with the first three; together they let a newcomer pick the project up
without any other history.

| Document                                 | Answers                                                           |
| ---------------------------------------- | ----------------------------------------------------------------- |
| [Project brief](docs/project-brief.md)   | What is this for, who is it for, what must it do, how do we work? |
| [Project status](docs/project-status.md) | Where are we now, what is verified, what is open, what is next?   |
| [Decision register](docs/decisions.md)   | What was decided, why, and who approved it?                       |

Plans awaiting or holding the owner's approval are in
[docs/plans/](docs/plans/).

Technical references:

- [Development environment](docs/development.md)
- [Browser testing](docs/browser-testing.md)
- [Browser support](docs/browser-support.md)
- [Secrets and Doppler](docs/secrets.md)
- [Architecture](docs/architecture.md)
- [Theming](docs/theming.md)
- [Public-site components](docs/components.md)
- [Rich text editor](docs/rich-text.md)
- [Catalog assessment](docs/catalog-assessment.md)
- [Hosting verification](docs/hosting-verification.md)
- [Guide to the studio](docs/guide/README.md), for the artist, and the
  [usability exercise](docs/guide/usability-exercise.md) it accompanies
- [Things to watch in the usability exercise](docs/usability-observations.md)
- [Frontend design audit, December 2026](docs/design-audit.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)
- [Agent instructions](AGENTS.md)

All rights reserved. Artwork and photographs are © Cornelia Hull.
