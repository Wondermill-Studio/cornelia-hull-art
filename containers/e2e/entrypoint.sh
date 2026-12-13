#!/bin/sh
# Start-up of the isolated browser-testing instance (compose.yaml, services
# e2e-app, e2e-queue and e2e-scheduler; docs/browser-testing.md). Runs from
# the bind-mounted project in the dev image, then hands over to the service
# command.
#
# E2E_ROLE=primary (e2e-app) prepares the instance and resets it to a known
# state; the others start after its healthcheck passes and use the key it
# generated. Any failed check or step stops the container with the
# error in its log; nothing is skipped silently.
set -eu

fail() {
    echo "e2e: $*" >&2
    exit 1
}

[ "${APP_ENV:-}" = "e2e" ] || fail "APP_ENV must be e2e (got '${APP_ENV:-}')."
[ -f .env.e2e ] || fail ".env.e2e is missing; without it Laravel would read the dev .env."
[ -f vendor/autoload.php ] && [ -d node_modules ] \
    || fail "vendor/ or node_modules/ is missing; start the dev stack once with 'make up' to install them."

# storage/ and bootstrap/cache must be this instance's own mounts, never the
# project folders the dev app uses (compose.yaml).
mountpoint -q /app/storage || fail "/app/storage is not the instance's own volume."
mountpoint -q /app/bootstrap/cache || fail "/app/bootstrap/cache is not the instance's own mount."

# A tmpfs for this container alone (and created without copying the dev
# app's files in), so this only ever removes the instance's own caches.
rm -f bootstrap/cache/*.php

key_file=storage/e2e-app.key

case "${E2E_ROLE:-}" in
    primary)
        rm -f /tmp/home/.e2e-ready

        mkdir -p storage/app/private storage/app/public \
            storage/framework/cache/data storage/framework/sessions \
            storage/framework/views storage/logs
        touch "storage/.e2e-storage"

        # A fresh throw-away key on every start, on the instance's volume
        # and never in the project. Every process in the instance reads it
        # from there (app/Testing/BrowserTestingInstance.php).
        (umask 077 && php -r 'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;' > "$key_file")

        # public/storage is shared with the dev app. It is a relative link,
        # so inside this container it resolves to this instance's volume.
        if [ ! -L public/storage ]; then
            php artisan storage:link --relative
        fi
        case "$(readlink public/storage)" in
            ../storage/app/public | ../storage/app/public/) ;;
            *) fail "public/storage must link to ../storage/app/public; it points to $(readlink public/storage)." ;;
        esac

        # Refuses to run unless the database ends in _test and the storage
        # root is marked as this instance's (app/Testing).
        php artisan e2e:reset --no-interaction

        touch /tmp/home/.e2e-ready
        ;;
    worker)
        [ -s "$key_file" ] || fail "$key_file is missing; e2e-app must start first."
        ;;
    *)
        fail "E2E_ROLE must be primary or worker (got '${E2E_ROLE:-}')."
        ;;
esac

exec "$@"
