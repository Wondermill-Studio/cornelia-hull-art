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

## Standards

- New behaviour comes with tests.
- No colors, fonts or secrets hard-coded: theme tokens and Doppler only.
- Migrations must be safe on production data.
- Update `docs/` when setup, hosting or secrets change.
