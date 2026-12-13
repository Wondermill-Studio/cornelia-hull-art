#!/bin/sh
# Runs the release tool against a real target from the operator's machine
# (make release-remote ARGS="…"; tools/release/README.md, "Operating a
# target").
#
# On the host it only checks and mounts; the tool runs in the operator
# container (containers/operator/Containerfile), with:
#
# - the repository at /app;
# - the operator's SSH agent: SSH_AUTH_SOCK must be a socket and ssh-add -l
#   must list a key. The socket is mounted; no key is ever copied;
# - with RELEASE_SETTINGS=<Doppler config> (stg, prd): that config's
#   settings, downloaded straight into a private folder (0700) under
#   $XDG_RUNTIME_DIR (else mktemp -d), mounted read-only at /settings as
#   /settings/settings.env, and removed on exit whatever happens. Never
#   on a command line, never in the container's environment;
# - with RECOVERY_DIR: that folder at /recovery (backup:keygen writes the
#   private key there, and never over an existing file; backup:verify
#   reads it); with BACKUPS_DIR: that folder at /backups (backup --pull,
#   backup:verify --restore-to).
#
# RELEASE_REMOTE_NETWORK (the rehearsal only) joins another container's
# network namespace, where the rehearsal's target listens.
set -eu

image=${OPERATOR_IMAGE:-localhost/cornelia-operator:latest}
project=cornelia-hull-art

fail() {
    printf 'release-remote: %s\n' "$*" >&2
    exit 2
}

[ "$#" -gt 0 ] || fail 'say what to run: make release-remote ARGS="status staging"'
[ -f tools/release/bin/release ] || fail 'run it from the repository (through make)'
[ -f tools/release/vendor/autoload.php ] || fail 'the tool has no packages yet: make release-deps'

# The SSH agent, with a key in it.
[ -n "${SSH_AUTH_SOCK:-}" ] || fail 'no SSH agent (SSH_AUTH_SOCK is not set): start one and add the key the host accepts (eval "$(ssh-agent -s)"; ssh-add ~/.ssh/<key>)'
[ -S "$SSH_AUTH_SOCK" ] || fail "SSH_AUTH_SOCK ($SSH_AUTH_SOCK) is not a socket"
command -v ssh-add >/dev/null 2>&1 || fail 'ssh-add is not installed here (it comes with the OpenSSH client)'

if ! ssh-add -l >/dev/null 2>&1; then
    fail 'the SSH agent holds no key (ssh-add -l lists none): ssh-add ~/.ssh/<the key the host accepts>'
fi

mounts=''
settings=''

cleanup() {
    if [ -n "$settings" ] && [ -d "$settings" ]; then
        rm -rf -- "$settings"
    fi
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

if [ -n "${RELEASE_SETTINGS:-}" ]; then
    case $RELEASE_SETTINGS in
    *[!a-z0-9_-]* | '') fail "RELEASE_SETTINGS names a Doppler config (letters, digits, _ and -): $RELEASE_SETTINGS" ;;
    esac

    command -v doppler >/dev/null 2>&1 || fail 'doppler is not installed here'

    if [ -n "${XDG_RUNTIME_DIR:-}" ] && [ -d "$XDG_RUNTIME_DIR" ] && [ -w "$XDG_RUNTIME_DIR" ]; then
        settings=$(mktemp -d "$XDG_RUNTIME_DIR/release-settings.XXXXXXXX")
    else
        settings=$(mktemp -d)
    fi

    chmod 0700 "$settings"

    if ! (umask 077 && doppler secrets download --project "$project" --config "$RELEASE_SETTINGS" --format env --no-file >"$settings/settings.env"); then
        fail "could not read the Doppler config $RELEASE_SETTINGS of $project (does it exist, and are you signed in?)"
    fi

    [ -s "$settings/settings.env" ] || fail "the Doppler config $RELEASE_SETTINGS is empty"
    mounts="$mounts -v $settings:/settings:ro"
fi

if [ -n "${RECOVERY_DIR:-}" ]; then
    [ -d "$RECOVERY_DIR" ] || fail "RECOVERY_DIR ($RECOVERY_DIR) is not a folder"
    mounts="$mounts -v $(cd "$RECOVERY_DIR" && pwd):/recovery"
fi

if [ -n "${BACKUPS_DIR:-}" ]; then
    [ -d "$BACKUPS_DIR" ] || fail "BACKUPS_DIR ($BACKUPS_DIR) is not a folder"
    mounts="$mounts -v $(cd "$BACKUPS_DIR" && pwd):/backups"
fi

podman image exists "$image" || podman build -t "$image" containers/operator

network=''

if [ -n "${RELEASE_REMOTE_NETWORK:-}" ]; then
    network="--network=container:$RELEASE_REMOTE_NETWORK"
fi

tty=''

if [ -t 0 ] && [ -t 1 ]; then
    tty='-t'
fi

# Paths with spaces are not supported in the mounts (split on purpose).
# shellcheck disable=SC2086
podman run --rm -i $tty \
    --userns=keep-id \
    --security-opt label=disable \
    $network \
    -v "$(pwd):/app" \
    -v "$SSH_AUTH_SOCK:/run/ssh-agent.sock" \
    -e SSH_AUTH_SOCK=/run/ssh-agent.sock \
    $mounts \
    "$image" "$@"
