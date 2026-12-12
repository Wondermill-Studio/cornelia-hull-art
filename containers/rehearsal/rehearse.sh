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
# archives in the app container) and git.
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

# HTTP status of a page of the rehearsal site, as a visitor sees it.
http() {
    op curl -s -o /dev/null -w '%{http_code}' -H 'Host: staging.corneliahull.com' "http://127.0.0.1$1"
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
trap 'rm -rf "$work"' EXIT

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
STRIPE_MODE=test
STRIPE_KEY=pk_test_rehearsal_only
STRIPE_SECRET=sk_test_rehearsal_only
STRIPE_WEBHOOK_SECRET=whsec_rehearsal_only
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
    out=$(op sh -c 'printf "{\"name\":\"staging\",\"root\":\"/x\",\"public\":\"/y\",\"php\":\"/opt/alt/php84/usr/bin/php\",\"transport\":\"ssh\",\"ssh\":{\"host\":\"127.0.0.1\",\"port\":22,\"user\":\"u100\",\"known_hosts\":\"tools/release/known_hosts\",\"identity\":\"/rehearsal/operator\"}}" > /tmp/unpinned.json && php tools/release/bin/release status /tmp/unpinned.json' 2>&1)
    echo "$out" | grep -q 'No host key is pinned'
}
check "an unpinned host is refused before connecting" unpinned

wrong_key() {
    out=$(op sh -c 'rm -f /tmp/fake-host /tmp/fake-host.pub; ssh-keygen -q -t ed25519 -N "" -f /tmp/fake-host; printf "127.0.0.1 %s\n" "$(cut -d" " -f1-2 /tmp/fake-host.pub)" > /tmp/wrong_known_hosts; sed "s#/rehearsal/known_hosts#/tmp/wrong_known_hosts#" tools/release/targets/rehearsal.json > /tmp/wrong.json; php tools/release/bin/release status /tmp/wrong.json' 2>&1)
    echo "$out" | grep -qi 'host key\|verification failed\|gave no answer'
}
check "a host whose key differs from the pinned one is refused" wrong_key

say "2. Install release A on the empty target"
install_a() {
    release install "$TARGET" "$ARCHIVE_A" --env-file=/rehearsal/staging.env --recovery-public-key="$PUBLIC_KEY" &&
        [ "$(current)" = "$NAME_A" ] &&
        [ "$(http /up)" = 200 ] &&
        on_host test -f "$SITE/default.php" &&
        on_host test -L "$SITE/storage"
}
check "install A: migrated, marked, serving (/up 200), placeholder kept, storage linked" install_a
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

say "4. A write, then deploy B (an additive, reviewed migration)"
sql staging -e "INSERT INTO settings (\`key\`, value) VALUES ('rehearsal.write', '\"before B\"')"
on_host sh -c "mkdir -p $ROOT/shared/storage/app/private/rehearsal && head -c 300000 /dev/urandom > $ROOT/shared/storage/app/private/rehearsal/photo.bin"
MEDIA_SHA=$(on_host sha256sum "$ROOT/shared/storage/app/private/rehearsal/photo.bin" | cut -c1-64)
deploy_b() {
    release plan "$ARCHIVE_B" --from-target="$TARGET" --out=/rehearsal/b.plan.json &&
        release deploy "$TARGET" "$ARCHIVE_B" --plan=/rehearsal/b.plan.json &&
        [ "$(current)" = "$NAME_B" ] &&
        [ "$(sql staging -e "SELECT COUNT(*) FROM migrations WHERE migration LIKE '%rehearsal_add_notes'")" = 1 ] &&
        [ "$(sql staging -e "SELECT value FROM settings WHERE \`key\` = 'rehearsal.write'")" = '"before B"' ] &&
        [ "$(http /up)" = 200 ] &&
        [ -n "$(on_host ls "$ROOT/shared/backups")" ]
}
check "deploy B: backed up, migrated, switched, the write kept, serving" deploy_b

say "5. Refusals that change nothing"
wrong_target() {
    op php -r '$p = json_decode(file_get_contents("/rehearsal/b.plan.json"), true); $p["target"] = "production"; file_put_contents("/tmp/wrong-target.plan.json", json_encode($p));'
    ! release deploy "$TARGET" "$ARCHIVE_B" --plan=/tmp/wrong-target.plan.json >/dev/null 2>&1 && [ "$(current)" = "$NAME_B" ]
}
check "a plan for production is refused on staging" wrong_target
stale_plan() {
    ! release deploy "$TARGET" "$ARCHIVE_B" --plan=/rehearsal/b.plan.json >/dev/null 2>&1 && [ "$(current)" = "$NAME_B" ] && [ "$(http /up)" = 200 ]
}
check "a plan whose expected state has passed is refused" stale_plan
corrupt() {
    op sh -c "cp $ARCHIVE_B /tmp/corrupt.tar.gz && printf 'X' | dd of=/tmp/corrupt.tar.gz bs=1 seek=5000 conv=notrunc 2>/dev/null"
    ! release deploy "$TARGET" /tmp/corrupt.tar.gz --plan=/rehearsal/b.plan.json >/dev/null 2>&1 && [ "$(current)" = "$NAME_B" ]
}
check "a corrupt archive is refused before it is sent" corrupt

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
    release rollback "$TARGET" --to="$NAME_A" && [ "$(current)" = "$NAME_A" ] && [ "$(http /up)" = 200 ]
}
check "rollback to A by code alone (B's migration reviewed as compatible)" rollback_a
forward_b() {
    release plan "$ARCHIVE_B" --from-target="$TARGET" --out=/rehearsal/b-again.plan.json &&
        release deploy "$TARGET" "$ARCHIVE_B" --plan=/rehearsal/b-again.plan.json &&
        [ "$(current)" = "$NAME_B" ] && [ "$(http /up)" = 200 ]
}
check "forward to B again (the database already ahead)" forward_b

say "8. An operation interrupted while writes are paused"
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

say "9. A backup that fails"
failed_backup() {
    on_host mv "$ROOT/shared/recovery.pub" "$ROOT/shared/recovery.pub.away"
    out=$(release backup "$TARGET" 2>&1)
    on_host mv "$ROOT/shared/recovery.pub.away" "$ROOT/shared/recovery.pub"
    echo "$out" | grep -q 'recovery public key' && [ "$(http /up)" = 200 ] && release recover "$TARGET" >/dev/null
}
check "a failed backup reopens the site and leaves the journal clean" failed_backup

say "10. Backup, copied off the target, checked, restored elsewhere"
SETS=/rehearsal/pulled
restore() {
    release backup "$TARGET" --pull="$SETS" > "$work/pull.log" 2>&1 || { cat "$work/pull.log"; return 1; }
    set=$(op sh -c "ls -1t $SETS | head -1")
    rm_restore=$(op sh -c "rm -rf /rehearsal/restored; echo ok")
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

say "11. A migration that fails part way (release C)"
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

say "Summary"
printf '%s\n\n%d passed, %d failed\n' "$summary" "$passed" "$failed"
printf 'The target is left as it is for inspection: %s\n' "$RH ps"
[ "$failed" -eq 0 ]
