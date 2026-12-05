# Contributing

## Workflow

1. Branch from `main`. `main` is protected: changes arrive by pull request
   with CI passing.
2. Open a pull request when a cohesive, substantial piece of work is ready
   for review (typically a phase or a feature), not for every change. Small
   fixes ride along on the branch in progress. Fill in the template.
3. Squash-merge.

## Commits

[Conventional Commits](https://www.conventionalcommits.org/):
`feat(gallery): add category filter`, `fix(checkout): ...`, `docs: ...`,
`chore: ...`. The lefthook `commit-msg` hook checks this (`make hooks`).

## Checks

`make ci` runs everything CI runs, inside the dev stack (`make up` first):

| Check                          | Command                                         |
| ------------------------------ | ----------------------------------------------- |
| PHP formatting (Pint)          | `composer lint:check`, fix with `composer lint` |
| PHP static analysis (Larastan) | `composer types:check`                          |
| JS/TS/CSS format and lint      | `npm run check`, fix with `npm run check:fix`   |
| TypeScript                     | `npm run types:check`                           |
| Tests                          | `php artisan test`                              |
| Production build               | `npm run build`                                 |

Interface changes are also checked in a headless browser. `make e2e` runs
the browser tests against an isolated instance of the application, never
the development site; `make e2e-gate` runs the small subset CI runs. See
[docs/browser-testing.md](docs/browser-testing.md).

## Keeping project knowledge current

The repository is the durable record. When your work changes any of these,
update it in the same branch:

| If you...                                                               | Update                                                       |
| ----------------------------------------------------------------------- | ------------------------------------------------------------ |
| Finish, start or block a piece of work; verify something; find a defect | [docs/project-status.md](docs/project-status.md)             |
| Make or change a product or architectural decision                      | [docs/decisions.md](docs/decisions.md), with who approved it |
| Change goals, scope, working agreements or phase criteria (owner only)  | [docs/project-brief.md](docs/project-brief.md)               |
| Change setup, hosting, secrets, tokens or component interfaces          | The matching technical document in `docs/`                   |

Record only what was actually decided or verified. Do not present an
inference as the owner's decision.

## Standards

- New behaviour comes with tests.
- No colors, fonts or secrets hard-coded: theme tokens and Doppler only.
- Migrations must be safe on production data.
- Keep the documentation current, as above.
