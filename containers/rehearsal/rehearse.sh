#!/bin/sh
# The deployment rehearsal (make release-rehearsal; tools/release/README.md).
#
# Runs the release tool, over SSH, against a disposable Hostinger-shaped
# target (containers/rehearsal), with real release archives of this
# repository, and checks each case of the deployment plan. Everything it
# makes lives in the rehearsal's own containers and volume, in releases/
# (ignored by git) and in two commits made only as git objects (no branch
# moves) for the releases that add migrations. `make release-rehearsal-down`
# discards the target, its database and its keys.
#
# Runs on the host with what the dev stack needs: podman, its compose
# provider, Doppler for the dev stack (through DC, which builds the
# archives in the app container) and git. The operator's path (the last
# section) also runs containers/operator/run.sh here, as the owner will,
# with a throwaway ssh-agent and a stand-in for doppler; it needs the
# OpenSSH client's ssh-agent and ssh-add.
set -u

: "${DC:?run this through make (DC is the dev stack compose command)}"

here=containers/rehearsal
RH="podman compose -f $here/compose.yaml"
TARGET=tools/release/targets/rehearsal.json
SITE=/home/u100/domains/staging.corneliahull.com/public_html
ROOT=/home/u100/apps/staging
passed=0
failed=0
summary=""

rh() { $RH "$@"; }
op() { rh exec -T rh-operator "$@"; }
on_host() { rh exec -T -u u100 rh-host "$@"; }
release() { op php tools/release/bin/release "$@"; }
sql() { rh exec -T rh-db mariadb -uroot -prehearsal-root -N -B "$@"; }
say() { printf '\n== %s\n' "$*"; }

check() {
    # check NAME COMMAND...: runs the command, records the case.
    name=$1
    shift

    if "$@"; then
        passed=$((passed + 1))
        summary="$summary
PASS  $name"
        printf 'PASS  %s\n' "$name"
    else
        failed=$((failed + 1))
        summary="$summary
FAIL  $name"
        printf 'FAIL  %s\n' "$name"
    fi
}

# HTTP status of a page of the rehearsal site, as a visitor who knows the
# password sees it (http), and as anyone else does (http_anonymous).
http() {
    op curl -s -o /dev/null -w '%{http_code}' -u rehearsal:rehearsal-password -H 'Host: staging.corneliahull.com' "http://127.0.0.1$1"
}
http_anonymous() {
    op curl -s -o /dev/null -w '%{http_code}' -H 'Host: staging.corneliahull.com' "http://127.0.0.1$1"
}

# The owner's own lines in the website folder's .htaccess, written before the
# installation as hPanel's password protection writes them, with the password
# file outside the website folder.
OWNER_RULES='# The owner'"'"'s own lines: the password, as hPanel writes it.
AuthType Basic
AuthName "Staging"
AuthUserFile /home/u100/.htpasswds/staging/passwd
Require valid-user'
owner_lines_kept() {
    [ "$(on_host head -n 5 "$SITE/.htaccess")" = "$OWNER_RULES" ] && [ "$(http_anonymous /up)" = 401 ]
}

current() { on_host cat "$ROOT/current" 2>/dev/null | tr -d '\n'; }

# --- the releases ------------------------------------------------------------

# A commit that adds files to its parent, made only as git objects: a
# temporary index, then commit-tree. Its dates are fixed, so the same
# commit (and the same archive) comes out on every run.
derive() {
    parent=$1
    message=$2
    seconds=$3
    shift 3
    index=$(mktemp)
    GIT_INDEX_FILE=$index git read-tree "$parent"

    while [ $# -gt 0 ]; do
        blob=$(git hash-object -w "$2")
        GIT_INDEX_FILE=$index git update-index --add --cacheinfo "100644,$blob,$1"
        shift 2
    done

    tree=$(GIT_INDEX_FILE=$index git write-tree)
    rm -f "$index"
    when="@$(($(git show -s --format=%ct "$parent") + seconds)) +0000"
    GIT_AUTHOR_DATE=$when GIT_COMMITTER_DATE=$when git commit-tree "$tree" -p "$parent" -m "$message"
}

# The migration reviews of $1 with the given migrations added (path sha256 compatible …).
reviews_with() {
    of=$1
    shift
    git show "$of:database/migration-reviews.json" | op php -r '
        $reviews = json_decode(stream_get_contents(STDIN), true);
        for ($i = 1; $i + 2 < $argc; $i += 3) {
            $reviews["reviews"][$argv[$i]] = ["sha256" => $argv[$i + 1], "previous_release_compatible" => $argv[$i + 2] === "yes", "note" => "Rehearsal only (containers/rehearsal)."];
        }
        echo json_encode($reviews, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    ' -- "$@"
}

archive_of() {
    short=$(printf %.12s "$1")
    ls releases/cornelia-hull-art-*-"$short".tar.gz 2>/dev/null | head -1
}

build() {
    found=$(archive_of "$1")

    if [ -z "$found" ]; then
        # shellcheck disable=SC2086
        $DC exec -T app php tools/release/bin/release build "$1" >&2 || return 1
        found=$(archive_of "$1")
    fi

    printf '%s' "$found"
}

work=$(mktemp -d)
agent_pid=''
finish() {
    [ -n "$agent_pid" ] && SSH_AGENT_PID=$agent_pid ssh-agent -k >/dev/null 2>&1
    rm -f tools/release/targets/rehearsal-agent.json tools/release/targets/rehearsal.known_hosts
    rm -rf "$work"
}
trap finish EXIT

cat > "$work/notes.php" <<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Rehearsal only (containers/rehearsal/rehearse.sh): an additive table.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rehearsal_notes', function (Blueprint $table) {
            $table->id();
            $table->string('note');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rehearsal_notes');
    }
};
PHP

cat > "$work/breaks.php" <<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Rehearsal only (containers/rehearsal/rehearse.sh): makes a table, then fails part way.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rehearsal_partial', function (Blueprint $table) {
            $table->id();
        });

        throw new RuntimeException('Rehearsal: this migration fails part way.');
    }

    public function down(): void
    {
        Schema::dropIfExists('rehearsal_partial');
    }
};
PHP

notes=database/migrations/2099_01_01_000000_rehearsal_add_notes.php
breaks=database/migrations/2099_01_02_000000_rehearsal_fails_part_way.php
sha() { sha256sum "$1" | cut -c1-64; }

say "Releases"
A=$(git rev-parse HEAD)
reviews_with "$A" "$notes" "$(sha "$work/notes.php")" yes > "$work/reviews-b.json"
B=$(derive "$A" "Rehearsal release B: an additive, reviewed migration" 60 "$notes" "$work/notes.php" database/migration-reviews.json "$work/reviews-b.json")
reviews_with "$B" "$breaks" "$(sha "$work/breaks.php")" yes > "$work/reviews-c.json"
C=$(derive "$B" "Rehearsal release C: a migration that fails part way" 120 "$breaks" "$work/breaks.php" database/migration-reviews.json "$work/reviews-c.json")
ARCHIVE_A=$(build "$A") && ARCHIVE_B=$(build "$B") && ARCHIVE_C=$(build "$C") || { echo "Building the releases failed."; exit 1; }
echo "A $ARCHIVE_A"
echo "B $ARCHIVE_B"
echo "C $ARCHIVE_C"
name_of() { basename "$1" .tar.gz | sed 's/^cornelia-hull-art-//'; }
NAME_A=$(name_of "$ARCHIVE_A")
NAME_B=$(name_of "$ARCHIVE_B")

# --- the operator's keys and the target's settings ---------------------------

say "Keys and settings (in the rehearsal's own volume)"
op sh -c '
    set -e
    umask 077
    [ -f /rehearsal/operator ] || ssh-keygen -q -t ed25519 -N "" -C rehearsal-operator -f /rehearsal/operator
    [ -f /rehearsal/recovery.key ] || php tools/release/bin/release backup:keygen /rehearsal/recovery.key >/dev/null
    [ -f /rehearsal/other.key ] || php tools/release/bin/release backup:keygen /rehearsal/other.key >/dev/null
    if [ ! -f /rehearsal/staging.env ]; then
        cat > /rehearsal/staging.env <<ENV
APP_NAME="Cornelia Hull"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(php -r "echo base64_encode(random_bytes(32));")
APP_URL=https://staging.corneliahull.com
SITE_TARGET=staging
SITE_ALLOW_INDEXING=false
INERTIA_SSR_ENABLED=false
LOG_CHANNEL=single
DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=staging
DB_USERNAME=staging
DB_PASSWORD=rehearsal-staging
DB_CONNECT_RETRY_MS=2000
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database
MAIL_MAILER=smtp
MAIL_HOST=smtp.rehearsal-mail.net
MAIL_PORT=1025
MAIL_FROM_ADDRESS=studio@corneliahull.com
MAIL_FROM_NAME="Cornelia Hull"
MAIL_ONLY_TO=rehearsal@corneliahull.com
ENV
    fi
    # Variants: a faulty setting, a harmless change, another APP_KEY.
    sed "s#^APP_URL=.*#APP_URL=http://staging.corneliahull.com#" /rehearsal/staging.env > /rehearsal/staging-faulty.env
    { cat /rehearsal/staging.env; echo LOG_LEVEL=warning; } > /rehearsal/staging-log.env
    sed "s#^APP_KEY=.*#APP_KEY=base64:$(php -r "echo base64_encode(random_bytes(32));")#" /rehearsal/staging-log.env > /rehearsal/staging-newkey.env
    for i in $(seq 1 30); do
        ssh-keyscan -T 2 -t ed25519 127.0.0.1 > /rehearsal/known_hosts.new 2>/dev/null && [ -s /rehearsal/known_hosts.new ] && break
        sleep 1
    done
    mv /rehearsal/known_hosts.new /rehearsal/known_hosts
' || { echo "Setting up keys failed."; exit 1; }
PUBLIC_KEY=$(op sh -c "sed -n 's/^public: //p' /rehearsal/recovery.key")
[ -n "$PUBLIC_KEY" ] || { echo "No recovery public key."; exit 1; }

# The target accepts the operator's key once it appears in the volume.
for i in $(seq 1 20); do
    op ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=/rehearsal/known_hosts -i /rehearsal/operator u100@127.0.0.1 true 2>/dev/null && break
    sleep 1
done

# --- the cases -----------------------------------------------------------------

say "1. A wrong or unpinned host key is refused before anything runs"
unpinned() {
    out=$(op sh -c ': > /tmp/empty_known_hosts && printf "{\"name\":\"staging\",\"root\":\"/x\",\"public\":\"/y\",\"php\":\"/opt/alt/php84/usr/bin/php\",\"transport\":\"ssh\",\"ssh\":{\"host\":\"127.0.0.1\",\"port\":22,\"user\":\"u100\",\"known_hosts\":\"/tmp/empty_known_hosts\",\"identity\":\"/rehearsal/operator\"}}" > /tmp/unpinned.json && php tools/release/bin/release status /tmp/unpinned.json' 2>&1)
    echo "$out" | grep -q 'No host key is pinned'
}
check "an unpinned host is refused before connecting" unpinned

wrong_key() {
    out=$(op sh -c 'rm -f /tmp/fake-host /tmp/fake-host.pub; ssh-keygen -q -t ed25519 -N "" -f /tmp/fake-host; printf "127.0.0.1 %s\n" "$(cut -d" " -f1-2 /tmp/fake-host.pub)" > /tmp/wrong_known_hosts; sed "s#/rehearsal/known_hosts#/tmp/wrong_known_hosts#" tools/release/targets/rehearsal.json > /tmp/wrong.json; php tools/release/bin/release status /tmp/wrong.json' 2>&1)
    echo "$out" | grep -qi 'host key\|verification failed\|gave no answer'
}
check "a host whose key differs from the pinned one is refused" wrong_key

say "2. The preflight, a faulty first installation refused, then installed (here behind a password)"
preflight() {
    release install "$TARGET" --check --env-file=/rehearsal/staging.env "$@"
}
preflight_without_password() {
    out=$(preflight "$ARCHIVE_A" 2>&1) && echo "$out" | grep -q "no password protection" && echo "$out" | grep -q "Nothing would stop an installation" && on_host test ! -e "$ROOT"
}
check "install --check on the empty target reports staging open without a password (D-290), passes, and makes nothing" preflight_without_password

# The owner chose to open staging without the password for now (D-290);
# the rehearsal adds one, as he may later, to prove deploys keep his lines.
op php -r 'echo "rehearsal:", password_hash("rehearsal-password", PASSWORD_BCRYPT), "\n";' |
    on_host sh -c 'umask 077 && mkdir -p /home/u100/.htpasswds/staging && cat > /home/u100/.htpasswds/staging/passwd'
printf '%s\n' "$OWNER_RULES" | on_host sh -c "cat > $SITE/.htaccess && chmod 0644 $SITE/.htaccess"

preflight_ready() {
    preflight "$ARCHIVE_A" > "$work/preflight.log" 2>&1 || { cat "$work/preflight.log"; return 1; }
    cat "$work/preflight.log"
    grep -q 'Nothing would stop an installation' "$work/preflight.log" &&
        grep -q '"tables":0' "$work/preflight.log" &&
        grep -q 'mariadb-dump' "$work/preflight.log" &&
        grep -q '"auth_type":"Basic"' "$work/preflight.log" &&
        on_host test ! -e "$ROOT" &&
        [ -z "$(on_host sh -c 'ls -d /home/u100/.release-check.* 2>/dev/null')" ] &&
        [ "$(http_anonymous /default.php)" = 401 ]
}
check "install --check on the protected, empty target: ready; database, PHP, dump client, disk reported; nothing made" preflight_ready

faulty_install() {
    out=$(release install "$TARGET" "$ARCHIVE_A" --env-file=/rehearsal/staging-faulty.env --recovery-public-key="$PUBLIC_KEY" 2>&1)
    status=$?
    echo "$out" | tail -4
    [ $status -ne 0 ] &&
        echo "$out" | grep -q 'nothing was migrated' &&
        echo "$out" | grep -q 'APP_URL must be' &&
        [ "$(sql staging -e 'SHOW TABLES' | wc -l)" -eq 0 ] &&
        on_host test ! -e "$SITE/index.php" &&
        on_host test ! -e "$ROOT/current" &&
        [ "$(http /up)" = 404 ] &&
        [ -z "$(on_host sh -c "ls $ROOT/incoming/ | grep -v '^helper-'")" ]
}
check "a faulty setting is refused before migrating: no table, the application not served, no copy of the settings left" faulty_install

install_a() {
    release install "$TARGET" "$ARCHIVE_A" --env-file=/rehearsal/staging.env --recovery-public-key="$PUBLIC_KEY" &&
        [ "$(current)" = "$NAME_A" ] &&
        [ "$(http /up)" = 200 ] &&
        on_host test -f "$SITE/default.php" &&
        on_host test -L "$SITE/storage" &&
        owner_lines_kept
}
check "install A after the fix (run again as it is): migrated, marked, serving behind the password, placeholder and the owner's lines kept" install_a
preflight_installed() {
    out=$(preflight 2>&1)
    [ $? -ne 0 ] && echo "$out" | grep -q 'private folder is not empty' && echo "$out" | grep -q 'database is not empty'
}
check "install --check on the installed target says why not" preflight_installed
check "install refuses a target that is not empty" sh -c "! $RH exec -T rh-operator php tools/release/bin/release install $TARGET $ARCHIVE_A --env-file=/rehearsal/staging.env --recovery-public-key=$PUBLIC_KEY >/dev/null 2>&1"
check "status reads the target (clean journal, marked staging)" sh -c "$RH exec -T rh-operator php tools/release/bin/release status $TARGET --json | grep -q '\"verdict\": \"clean\"'"

say "3. Cron runs the scheduler and the queue, one minute (here 20 s) at a time"
cron_runs() {
    for i in $(seq 1 30); do
        on_host grep -q 'Running\|No scheduled commands\|INFO' "$ROOT/shared/storage/logs/cron.log" 2>/dev/null && return 0
        on_host test -s "$ROOT/shared/storage/logs/cron.log" && return 0
        sleep 2
    done
    return 1
}
check "the cron wrapper ran against the active release" cron_runs

say "4. A write; an unpacking killed part way; then deploy B (an additive, reviewed migration)"
sql staging -e "INSERT INTO settings (\`key\`, value) VALUES ('rehearsal.write', '\"before B\"')"
on_host sh -c "mkdir -p $ROOT/shared/storage/app/private/rehearsal && head -c 300000 /dev/urandom > $ROOT/shared/storage/app/private/rehearsal/photo.bin"
MEDIA_SHA=$(on_host sha256sum "$ROOT/shared/storage/app/private/rehearsal/photo.bin" | cut -c1-64)
partials() { on_host sh -c "ls -d $ROOT/releases/.partial-* 2>/dev/null | wc -l"; }
killed_unpack() {
    release plan "$ARCHIVE_B" --from-target="$TARGET" --out=/rehearsal/b.plan.json || return 1
    # Kills the helper the moment its unpacking folder appears ([r]: not this shell).
    on_host sh -c "for i in \$(seq 1 2400); do if ls -d $ROOT/releases/.partial-* >/dev/null 2>&1; then pkill -9 -f 'incoming/helpe[r]-.* deploy '; exit 0; fi; sleep 0.025; done; exit 1" &
    killer=$!
    release deploy "$TARGET" "$ARCHIVE_B" --plan=/rehearsal/b.plan.json > "$work/killed-unpack.log" 2>&1
    wait "$killer" || { echo 'The unpacking was not caught part way.'; return 1; }
    tail -2 "$work/killed-unpack.log"
    [ "$(partials)" -ge 1 ] &&
        [ "$(current)" = "$NAME_A" ] && [ "$(http /up)" = 200 ] &&
        release status "$TARGET" --json > "$work/after-kill.json" &&
        grep -q '"releases/.partial-' "$work/after-kill.json" &&
        grep -q '"verdict": "nothing-changed"' "$work/after-kill.json"
}
check "an unpacking killed part way changes nothing the site uses; its folder is reported by status" killed_unpack
deploy_b() {
    release deploy "$TARGET" "$ARCHIVE_B" --plan=/rehearsal/b.plan.json &&
        [ "$(partials)" -eq 0 ] &&
        [ "$(current)" = "$NAME_B" ] &&
        [ "$(sql staging -e "SELECT COUNT(*) FROM migrations WHERE migration LIKE '%rehearsal_add_notes'")" = 1 ] &&
        [ "$(sql staging -e "SELECT value FROM settings WHERE \`key\` = 'rehearsal.write'")" = '"before B"' ] &&
        [ "$(http /up)" = 200 ] &&
        [ -n "$(on_host ls "$ROOT/shared/backups")" ] &&
        owner_lines_kept
}
check "deploy B: the killed unpacking's folder removed, backed up, migrated, switched, the write and the owner's lines kept" deploy_b

say "5. Refusals that change nothing"
wrong_target() {
    op php -r '$p = json_decode(file_get_contents("/rehearsal/b.plan.json"), true); $p["target"] = "production"; file_put_contents("/tmp/wrong-target.plan.json", json_encode($p));'
    ! release deploy "$TARGET" "$ARCHIVE_B" --plan=/tmp/wrong-target.plan.json >/dev/null 2>&1 && [ "$(current)" = "$NAME_B" ]
}
check "a plan for production is refused on staging" wrong_target
stale_plan() {
    out=$(release deploy "$TARGET" "$ARCHIVE_B" --plan=/rehearsal/b.plan.json 2>&1)
    [ $? -ne 0 ] && echo "$out" | grep -q 'already the active release' && [ "$(current)" = "$NAME_B" ] && [ "$(http /up)" = 200 ]
}
check "a plan whose expected state has passed (and that would deploy the active release again) is refused" stale_plan
corrupt() {
    op sh -c "cp $ARCHIVE_B /tmp/corrupt.tar.gz && printf 'X' | dd of=/tmp/corrupt.tar.gz bs=1 seek=5000 conv=notrunc 2>/dev/null"
    ! release deploy "$TARGET" /tmp/corrupt.tar.gz --plan=/rehearsal/b.plan.json >/dev/null 2>&1 && [ "$(current)" = "$NAME_B" ]
}
check "a corrupt archive is refused before it is sent" corrupt
lines_below_marker() {
    on_host cp "$SITE/.htaccess" "$ROOT/htaccess.kept"
    on_host sh -c "printf '\n# Added later by hPanel, below the marker\nAuthName \"Staging, renamed\"\n' >> $SITE/.htaccess"
    before=$(on_host sha256sum "$SITE/.htaccess")
    out=$(release rollback "$TARGET" --to="$NAME_A" 2>&1)
    refused=$?
    after=$(on_host sha256sum "$SITE/.htaccess")
    on_host sh -c "cat $ROOT/htaccess.kept > $SITE/.htaccess && rm $ROOT/htaccess.kept"
    echo "$out" | tail -2
    [ $refused -ne 0 ] && echo "$out" | grep -q 'below the release marker' && [ "$before" = "$after" ] && [ "$(current)" = "$NAME_B" ] && [ "$(http /up)" = 200 ]
}
check "lines added below the release marker stop a rollback (or deploy), and nothing changes" lines_below_marker

say "6. Requests in flight, and two operations at once"
# A request in flight holds the gate lock shared, as the front controller does.
in_flight() { on_host sh -c "flock -s $ROOT/shared/locks/gate.lock sleep $1 >/dev/null 2>&1 &"; }
waits_for_requests() {
    in_flight 8
    started=$(date +%s)
    release backup "$TARGET" > "$work/drain.log" 2>&1 || { cat "$work/drain.log"; return 1; }
    [ $(($(date +%s) - started)) -ge 7 ] && grep -q 'made and checked' "$work/drain.log" && [ "$(http /up)" = 200 ]
}
check "the backup waits for a request in flight before it starts" waits_for_requests
two_at_once() {
    in_flight 10
    rh exec -T rh-operator php tools/release/bin/release backup "$TARGET" > "$work/first.log" 2>&1 &
    sleep 4
    second=$(release rollback "$TARGET" --to="$NAME_A" 2>&1)
    wait
    echo "$second" | grep -q 'holds the deployment lock' && [ "$(current)" = "$NAME_B" ] && grep -q 'made and checked' "$work/first.log"
}
check "a second operation while one runs is refused; the first completes" two_at_once

say "7. Compatible rollback to A, then forward to B again"
rollback_a() {
    release rollback "$TARGET" --to="$NAME_A" && [ "$(current)" = "$NAME_A" ] && [ "$(http /up)" = 200 ] && owner_lines_kept
}
check "rollback to A by code alone (B's migration reviewed as compatible); the owner's lines kept" rollback_a
forward_b() {
    release plan "$ARCHIVE_B" --from-target="$TARGET" --out=/rehearsal/b-again.plan.json &&
        release deploy "$TARGET" "$ARCHIVE_B" --plan=/rehearsal/b-again.plan.json &&
        [ "$(current)" = "$NAME_B" ] && [ "$(http /up)" = 200 ] && owner_lines_kept
}
check "forward to B again (the database already ahead)" forward_b

say "8. Settings changed after the installation"
env_sha() { on_host sha256sum "$ROOT/shared/.env" | cut -c1-64; }
settings_applied() {
    out=$(release settings "$TARGET" --env-file=/rehearsal/staging-log.env 2>&1) || { echo "$out"; return 1; }
    echo "$out" | tail -2
    echo "$out" | grep -q 'Changed: LOG_LEVEL' &&
        on_host grep -q '^LOG_LEVEL=warning' "$ROOT/shared/.env" &&
        on_host grep -q '^LOG_LEVEL=warning' "$ROOT/releases/$NAME_B/.env" &&
        [ "$(on_host stat -c %a "$ROOT/shared/.env.previous")" = 600 ] &&
        ! on_host grep -q '^LOG_LEVEL' "$ROOT/shared/.env.previous" &&
        [ "$(http /up)" = 200 ] && ! echo "$out" | grep -q 'rehearsal-staging'
}
check "a settings change is applied with writes paused; the previous file kept (0600); no value printed" settings_applied
settings_new_key() {
    before=$(env_sha)
    out=$(release settings "$TARGET" --env-file=/rehearsal/staging-newkey.env 2>&1)
    [ $? -ne 0 ] && echo "$out" | grep -q 'another APP_KEY' && [ "$(env_sha)" = "$before" ] && [ "$(http /up)" = 200 ]
}
check "a settings change with another APP_KEY is refused; nothing changes" settings_new_key
settings_failing() {
    before=$(env_sha)
    out=$(release settings "$TARGET" --env-file=/rehearsal/staging-faulty.env 2>&1)
    status=$?
    echo "$out" | tail -2
    [ $status -ne 0 ] && echo "$out" | grep -q 'previous settings are back' &&
        [ "$(env_sha)" = "$before" ] && [ "$(http /up)" = 200 ] &&
        release status "$TARGET" --json | grep -q '"verdict": "clean"' &&
        [ -z "$(on_host sh -c "ls $ROOT/incoming/ | grep '^settings-'")" ]
}
check "a settings change that fails its checks is put back, the site reopened on the previous settings" settings_failing

say "9. An operation interrupted while writes are paused"
interrupted() {
    in_flight 30
    rh exec -T rh-operator php tools/release/bin/release backup "$TARGET" > "$work/killed.log" 2>&1 &
    # Killed while it waits for the request: the gate closed, the database untouched.
    for i in $(seq 1 40); do
        on_host test -f "$ROOT/shared/storage/framework/down" && break
        sleep 0.5
    done
    sleep 1
    on_host pkill -9 -f 'incoming/helper-' || true
    on_host pkill -f 'sleep 30' || true
    wait
    [ "$(http /up)" = 503 ] &&
        release status "$TARGET" --json | grep -q '"verdict": "safe-to-reopen"' &&
        release recover "$TARGET" --apply &&
        [ "$(http /up)" = 200 ]
}
check "a helper killed with writes paused leaves the site paused; recover --apply reopens it" interrupted

say "10. A backup that fails"
failed_backup() {
    on_host mv "$ROOT/shared/recovery.pub" "$ROOT/shared/recovery.pub.away"
    out=$(release backup "$TARGET" 2>&1)
    on_host mv "$ROOT/shared/recovery.pub.away" "$ROOT/shared/recovery.pub"
    echo "$out" | grep -q 'recovery public key' && [ "$(http /up)" = 200 ] && release recover "$TARGET" >/dev/null
}
check "a failed backup reopens the site and leaves the journal clean" failed_backup

say "11. Backup, copied off the target, checked, restored elsewhere"
SETS=/rehearsal/pulled
restore() {
    release backup "$TARGET" --pull="$SETS" > "$work/pull.log" 2>&1 || { cat "$work/pull.log"; return 1; }
    set=$(op sh -c "ls -1t $SETS | head -1")
    op sh -c "rm -rf /rehearsal/restored"
    ! release backup:verify "$SETS/$set" --key=/rehearsal/other.key >/dev/null 2>&1 || return 1
    release backup:verify "$SETS/$set" --key=/rehearsal/recovery.key --restore-to=/rehearsal/restored >/dev/null || return 1
    sql -e "DROP DATABASE IF EXISTS restore_drill; CREATE DATABASE restore_drill"
    op sh -c 'gunzip -c /rehearsal/restored/database.sql.gz' | rh exec -T rh-db mariadb -uroot -prehearsal-root restore_drill || return 1
    [ "$(sql restore_drill -e "SELECT value FROM settings WHERE \`key\` = 'rehearsal.write'")" = '"before B"' ] &&
        [ "$(sql restore_drill -e "SELECT value FROM settings WHERE \`key\` = 'deployment.target'")" = '"staging"' ] &&
        [ "$(sql restore_drill -e 'SELECT COUNT(*) FROM migrations')" = "$(sql staging -e 'SELECT COUNT(*) FROM migrations')" ] &&
        [ "$(op sha256sum /rehearsal/restored/media/private/rehearsal/photo.bin | cut -c1-64)" = "$MEDIA_SHA" ]
}
check "a set pulled here verifies, refuses the wrong key, and restores (rows, mark, photograph byte for byte)" restore

say "12. A migration that fails part way (release C), resolved by the owner"
failing_migration() {
    release plan "$ARCHIVE_C" --from-target="$TARGET" --out=/rehearsal/c.plan.json || return 1
    ! release deploy "$TARGET" "$ARCHIVE_C" --plan=/rehearsal/c.plan.json >/dev/null 2>&1 &&
        [ "$(current)" = "$NAME_B" ] &&
        [ "$(http /up)" = 503 ] &&
        release status "$TARGET" --json | grep -q '"verdict": "uncertain-database"' &&
        ! release recover "$TARGET" --apply >/dev/null 2>&1 &&
        [ "$(http /up)" = 503 ]
}
check "a failed migration leaves writes paused; recover will not reopen it" failing_migration
resolved() {
    wrong=$(release recover "$TARGET" --resolve=resume-activation --serve="$NAME_B" 2>&1)
    echo "$wrong" | grep -q 'not resume-activation' || return 1
    out=$(release recover "$TARGET" --resolve=uncertain-database --serve="$NAME_B" 2>&1) || { echo "$out"; return 1; }
    echo "$out" | grep 'Recorded:'
    echo "$out" | grep -q "Recorded: The owner has looked into staging, whose last operation (deploy .*) was left uncertain-database, and asserts that its database is fit for release $NAME_B" &&
        [ "$(http /up)" = 200 ] &&
        release status "$TARGET" --json | grep -q '"verdict": "clean"' &&
        on_host grep -q '"asserted"' "$ROOT/shared/journal/operations.jsonl"
}
check "recover --resolve: the owner's assertion recorded in the journal; B checked and serving again" resolved

say "13. The operator's path (make release-remote): a throwaway agent, a stand-in for doppler"
OPERATOR="sh containers/operator/run.sh"
operator_refusals() {
    a=$(env -u SSH_AUTH_SOCK $OPERATOR status x 2>&1)
    b=$(SSH_AUTH_SOCK=$work/no-such-socket $OPERATOR status x 2>&1)
    eval "$(ssh-agent -s -a "$work/agent.sock")" >/dev/null && agent_pid=$SSH_AGENT_PID
    c=$(SSH_AUTH_SOCK=$work/agent.sock $OPERATOR status x 2>&1)
    printf '%s\n%s\n%s\n' "$a" "$b" "$c"
    echo "$a" | grep -q 'no SSH agent' && echo "$b" | grep -q 'is not a socket' && echo "$c" | grep -q 'holds no key'
}
check "the wrapper refuses without an agent, with a path that is not a socket, and with an agent holding no key" operator_refusals

# The rehearsal's operator key goes into the throwaway agent only; the
# target file and its pinned key are generated where git ignores them.
op cat /rehearsal/operator > "$work/operator.key" && chmod 0600 "$work/operator.key"
SSH_AUTH_SOCK=$work/agent.sock ssh-add -q "$work/operator.key" && rm -f "$work/operator.key"
op cat /rehearsal/known_hosts > tools/release/targets/rehearsal.known_hosts
printf '{"name":"staging","root":"%s","public":"%s","php":"/opt/alt/php84/usr/bin/php","transport":"ssh","ssh":{"host":"127.0.0.1","port":22,"user":"u100","known_hosts":"tools/release/targets/rehearsal.known_hosts"}}\n' "$ROOT" "$SITE" > tools/release/targets/rehearsal-agent.json
mkdir -p "$work/bin"
cat > "$work/bin/doppler" <<'SH'
#!/bin/sh
# A stand-in for doppler: records how it was called and where its output
# goes (the mode of that file and of its folder), then prints the settings.
out=$(readlink "/proc/$$/fd/1")
printf 'args: %s\nfile: %s %s\nfolder: %s\n' "$*" "$(stat -c %a "$out")" "$out" "$(stat -c %a "$(dirname "$out")")" >> "$FAKE_DOPPLER_LOG"
[ "$*" = "secrets download --project cornelia-hull-art --config rehearsal --format env --no-file" ] || exit 1
cat "$FAKE_DOPPLER_SETTINGS"
SH
chmod +x "$work/bin/doppler"
{ op cat /rehearsal/staging.env; echo 'LOG_LEVEL=notice'; } > "$work/doppler-settings.env"
chmod 0600 "$work/doppler-settings.env"
RH_NET=$(rh ps -q rh-db)

operator_settings() {
    runtime=${XDG_RUNTIME_DIR:-/nonexistent}
    before=$(ls -d "$runtime"/release-settings.* 2>/dev/null)
    out=$(FAKE_DOPPLER_LOG=$work/doppler.log FAKE_DOPPLER_SETTINGS=$work/doppler-settings.env PATH="$work/bin:$PATH" \
        RELEASE_SETTINGS=rehearsal RELEASE_REMOTE_NETWORK=$RH_NET SSH_AUTH_SOCK=$work/agent.sock \
        $OPERATOR settings tools/release/targets/rehearsal-agent.json --env-file=/settings/settings.env 2>&1)
    status=$?
    after=$(ls -d "$runtime"/release-settings.* 2>/dev/null)
    echo "$out" | tail -3
    cat "$work/doppler.log"
    [ $status -eq 0 ] && echo "$out" | grep -q 'Changed: LOG_LEVEL' &&
        grep -q '^file: 600 ' "$work/doppler.log" && grep -q '^folder: 700' "$work/doppler.log" &&
        [ "$before" = "$after" ] &&
        on_host grep -q '^LOG_LEVEL=notice' "$ROOT/shared/.env" && [ "$(http /up)" = 200 ]
}
check "settings from Doppler through the wrapper: a private folder (0700, file 0600), mounted read-only, removed afterwards; applied over SSH with the agent" operator_settings
operator_status() {
    out=$(RELEASE_REMOTE_NETWORK=$RH_NET SSH_AUTH_SOCK=$work/agent.sock ${MAKE:-make} --no-print-directory release-remote ARGS="status tools/release/targets/rehearsal-agent.json" 2>&1)
    status=$?
    echo "$out" | tail -16
    [ $status -eq 0 ] && echo "$out" | grep -q "current *'$NAME_B'" && echo "$out" | grep -q 'dump client.*mariadb-dump'
}
check "make release-remote ARGS=\"status …\" reads the target through the agent" operator_status

say "Summary"
printf '%s\n\n%d passed, %d failed\n' "$summary" "$passed" "$failed"
printf 'The target is left as it is for inspection: %s\n' "$RH ps"
[ "$failed" -eq 0 ]
