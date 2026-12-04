# Secrets and Doppler

Secrets live in Doppler, never in git. `.env` is ignored and only a fallback
for running without Doppler; `.env.example` holds names and safe defaults.

## Layout

Doppler project `cornelia-hull-art`, one config per environment:

| Config | Used by                     |
| ------ | --------------------------- |
| `dev`  | Local dev stack (`make up`) |
| `stg`  | Staging, if one is set up   |
| `prd`  | Production on Hostinger     |

`doppler.yaml` pins this checkout to `cornelia-hull-art` / `dev`.

## How values reach the app

`make up` runs `doppler run -- podman compose up -d`. Doppler puts the config
into the environment, `compose.yaml` passes the listed variables into the
containers, and Laravel reads them. Real environment variables take
precedence over `.env`.

To run a one-off command with secrets: `doppler run -- php artisan tinker`.

## Adding or changing a secret

1. `doppler secrets set NAME=value` (add `--config prd` for production).
2. Add `NAME` to `.env.example` with an empty or safe value.
3. If containers need it, add `NAME` to the `environment` block in
   `compose.yaml`.
4. Read it through `config/*.php` with `env()`; never call `env()` elsewhere.

## Rules

- No secret in code, commits, issues, PRs or logs.
- GitHub Actions gets only a Doppler service token (added with the deploy
  workflow), not individual secrets.
- Production keys are separate from dev keys. Stripe uses test keys in `dev`.
- If a secret leaks, rotate it in its source system and in Doppler first,
  then clean up.
