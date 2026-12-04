#!/bin/sh
# Prepares the project, then hands over to the service command.
#
# Only the primary service (app, DEV_ROLE=primary) prepares; the others start
# after its healthcheck passes (see compose.yaml), so nothing races. Every
# step is safe to repeat, and any step that fails stops the container with
# the error visible in `make logs`.
set -eu

if [ "${DEV_ROLE:-}" = "primary" ]; then
    rm -f /tmp/home/.dev-ready

    [ -f vendor/autoload.php ] || composer install --no-interaction --prefer-dist
    [ -d node_modules ] || npm ci

    # Relative link, so it resolves the same on the host, in the container
    # and on the production server.
    if [ -L public/storage ] && [ "$(readlink public/storage)" != "../storage/app/public" ]; then
        rm public/storage
    fi
    [ -L public/storage ] || php artisan storage:link --relative

    php artisan migrate --force --no-interaction

    touch /tmp/home/.dev-ready
fi

exec "$@"
