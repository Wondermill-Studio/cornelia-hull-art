#!/bin/sh
# One browser test run against a fresh browser-testing instance
# (docs/browser-testing.md). Called by `make e2e`, `make e2e-gate` and
# `make screenshots`; its arguments go to `playwright test`. Runs on the host
# with only what the dev stack already needs: podman, its compose provider
# and Doppler (through DC, the Makefile's compose command).
#
#   1. Takes a lock, so a second run fails at once instead of resetting the
#      instance under the first.
#   2. Ensures the database cornelia_e2e_test and its own account exist.
#   3. Recreates the instance; its start-up resets the database and storage.
#   4. Builds the assets it serves.
#   5. Runs Playwright, writing output to a folder of its own for this run.
#
# The instance is left running afterwards so it can be inspected; `make up`
# and `make down` remove it.
set -eu

: "${DC:?run this through make (DC is the compose command)}"
: "${IMAGE:?run this through make (IMAGE is the dev image)}"

lock=cornelia-hull-art-e2e-lock
runner=cornelia-hull-art-e2e-run
services="e2e-mail e2e-app e2e-queue e2e-scheduler"
runs=storage/app/browser/runs
keep_runs=10

compose() {
    # DC is several words on purpose (e.g. "doppler run -- podman compose").
    # shellcheck disable=SC2086
    $DC --profile browser "$@"
}

# 1. The lock is a named container: Podman lets only one container hold a
# name, so of two runs started together exactly one gets it. It removes
# itself after two hours, so a run killed before it could clean up does not
# block the next one for longer than that.
if ! error=$(podman run -d --rm --name "$lock" --network none \
    --label cornelia-hull-art.role=e2e-lock \
    --entrypoint sleep "$IMAGE" 7200 2>&1 >/dev/null); then
    if podman container exists "$lock"; then
        since=$(podman container inspect --format '{{.Created}}' "$lock")
        echo "Another browser test run is in progress (started $since)." >&2
        echo "Wait for it to finish. If no run is active, remove the stale lock: podman rm -f $lock" >&2
    else
        echo "Could not take the browser test lock: $error" >&2
    fi
    exit 1
fi

release() {
    # An interrupted run (Ctrl-C) must not leave Playwright running against
    # an instance that is no longer locked.
    if podman container exists "$runner"; then
        podman rm -f -t 2 "$runner" >/dev/null \
            || echo "warning: could not stop the test container $runner" >&2
    fi
    podman rm -f -t 0 "$lock" >/dev/null \
        || echo "warning: could not remove the lock container $lock; it expires on its own within two hours" >&2
}
trap release EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

if [ -z "$(compose ps -q --status running db)" ]; then
    echo "The dev stack's database is not running. Start the stack first: make up" >&2
    exit 1
fi

# 2. An account that can reach the browser-test database and nothing else.
# Values match .env.e2e (committed; the database is throw-away).
compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot' <<'SQL'
CREATE DATABASE IF NOT EXISTS cornelia_e2e_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'cornelia_e2e'@'%' IDENTIFIED BY 'e2e-only';
GRANT ALL PRIVILEGES ON cornelia_e2e_test.* TO 'cornelia_e2e'@'%';
SQL

# 3. --no-deps: never let this recreate or restart the dev stack's db
# container, whose network namespace every service shares. e2e-queue and
# e2e-scheduler still wait for e2e-app to report healthy.
# shellcheck disable=SC2086
compose rm --stop --force $services
# shellcheck disable=SC2086
if ! compose up -d --no-deps $services; then
    echo "The browser-testing instance did not start. Its log:" >&2
    compose logs --tail 60 e2e-app >&2
    exit 1
fi

# 4. Compiled assets, as in production; the instance ignores public/hot.
echo "Building assets..."
compose exec -T e2e-app npm run build --silent -- --logLevel warn

# 5. Run, with output under a folder named for this run.
run_id=$(date -u +%Y%m%dT%H%M%SZ)-$$
set +e
# E2E_ENGINE names the engine for playwright.browsers.config.ts
# (`make e2e-browsers`); empty for every other run.
compose run --rm --no-deps --name "$runner" -e E2E_RUN_ID="$run_id" \
    -e E2E_ENGINE="${E2E_ENGINE:-}" \
    browser npx playwright test "$@"
status=$?
set -e

if [ -d "$runs" ]; then
    # Keep the newest runs; run folders sort by their start time.
    ls -1 "$runs" | sort -r | tail -n +$((keep_runs + 1)) | while read -r old; do
        rm -rf "${runs:?}/$old"
    done
fi

echo "Run output: $runs/$run_id (HTML report: $runs/$run_id/report/index.html)"
exit "$status"
