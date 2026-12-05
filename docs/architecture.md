# Architecture

A short map of the codebase. The
[project plan](https://claude.ai/artifact/TuXBG5x4kYW9iDxhMmWxkS) has the full
picture, including what is planned but not built yet.

## Shape

One Laravel application serves everything. Pages are React components
rendered through Inertia, so there is no separate API: a controller returns
a page name and props, and navigation behaves like a single-page app.

| Layer                 | Where                         | Notes                                                                                    |
| --------------------- | ----------------------------- | ---------------------------------------------------------------------------------------- |
| Routes                | `routes/`                     | Typed for React by Laravel Wayfinder                                                     |
| Controllers, requests | `app/Http/`                   | Validation in form requests                                                              |
| Domain                | `app/Models/`, `app/Actions/` |                                                                                          |
| Pages                 | `resources/js/pages/`         | One file per Inertia page                                                                |
| Components            | `resources/js/components/`    | shadcn/ui in `components/ui/`; public site in `components/site/` ([list](components.md)) |
| Styles                | `resources/css/`              | Tailwind v4; tokens as CSS variables; one file per theme ([theming](theming.md))         |
| Tests                 | `tests/`                      | PHPUnit on MariaDB (`cornelia_test`)                                                     |

## Conventions

- **No colors or fonts in components.** Components use token utilities
  (`bg-background`, `text-foreground`, ...). Themes change the variables.
- **One component, optional parameters.** Prefer a prop over a near-copy.
- **Authentication** is Laravel Fortify: password, TOTP two-factor with
  recovery codes, passkeys.
- **Hosting constraints** shape the design: Hostinger shared hosting has no
  long-running processes and no Node, so queues are drained by cron and
  assets are built in CI.
