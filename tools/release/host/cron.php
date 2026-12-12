<?php

/*
 * CorneliaHull.com: the one cron entry of a hosted target (tools/release).
 * hPanel runs it every minute, by the full path of PHP 8.4:
 *
 *   /opt/alt/php84/usr/bin/php <root>/cron.php
 *
 * The host has no supervisor for long-running processes, so the scheduler
 * and the queue run here, one minute at a time:
 *
 * - One run at a time, by its own lock: the host was seen not to start a
 *   run while one was going, but does not document it.
 * - Nothing while a deploy has the gate closed, and a shared hold on the
 *   gate lock for the whole run, so a deploy's drain waits for it.
 * - The release named by the pointer, read at the start of the run.
 * - `schedule:run`, then the queue until it is empty or about 50 seconds
 *   have passed (a job already started is finished: a photograph's sizes
 *   can take longer; the next minute's run then finds the lock held and
 *   leaves it).
 *
 * Its output is appended to the shared storage's logs/cron.log.
 * __TARGET_ROOT__ and __PHP__ are filled in when it is installed.
 */

$root = '__TARGET_ROOT__';
$php = '__PHP__';
$storage = $root.'/shared/storage';
$log = $storage.'/logs/cron.log';

$note = static function (string $line) use ($log): void {
    @file_put_contents($log, gmdate('Y-m-d\TH:i:s\Z').' cron: '.$line."\n", FILE_APPEND | LOCK_EX);
};

$run = @fopen($root.'/shared/locks/cron.lock', 'c');

if ($run === false || ! flock($run, LOCK_EX | LOCK_NB)) {
    exit(0); // the previous run is still going
}

$closed = static fn (): bool => is_file($storage.'/framework/down');

if ($closed()) {
    exit(0);
}

$gate = @fopen($root.'/shared/locks/gate.lock', 'c');

if ($gate === false || ! flock($gate, LOCK_SH | LOCK_NB) || $closed()) {
    exit(0); // a deploy is under way
}

$release = trim((string) @file_get_contents($root.'/current'));

if (preg_match('/^\d{8}T\d{6}Z-[0-9a-f]{12}$/', $release) !== 1 || ! is_file($root.'/releases/'.$release.'/artisan')) {
    $note('no active release; nothing run');
    exit(1);
}

$artisan = static function (array $arguments) use ($php, $root, $release, $storage, $log, $note): int {
    $process = proc_open(
        [$php, $root.'/releases/'.$release.'/artisan', ...$arguments, '--no-interaction'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        $root.'/releases/'.$release,
        ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => (string) getenv('HOME'), 'LARAVEL_STORAGE_PATH' => $storage],
    );

    if (! is_resource($process)) {
        $note('could not start '.$arguments[0]);

        return 1;
    }

    $status = proc_close($process);

    if ($status !== 0) {
        $note($arguments[0].' exited '.$status);
    }

    return $status;
};

$scheduled = $artisan(['schedule:run']);
$queued = $artisan(['queue:work', '--stop-when-empty', '--max-time=50', '--memory=512']);

exit($scheduled === 0 && $queued === 0 ? 0 : 1);
