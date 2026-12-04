# Security

## Reporting a problem

Please do not open a public issue. Use GitHub's private vulnerability
reporting on this repository (Security → Report a vulnerability). Include
what you found, how to reproduce it, and the impact you expect.

## Practices

- Secrets are held in Doppler and never committed. See
  [docs/secrets.md](docs/secrets.md).
- Sign-in uses Laravel Fortify with TOTP two-factor, recovery codes and
  passkeys; login and two-factor attempts are rate limited.
- Dependencies are updated weekly by Dependabot; GitHub Actions are pinned
  to commit SHAs.
- CI runs with read-only repository permissions.
