<?php

/*
 * CorneliaHull.com: the fixed front controller of a hosted target
 * (tools/release, D-285). It is installed once in the website's public
 * folder as index.php and is never replaced by a deploy. Every request
 * that is not a file in the public folder comes here.
 *
 * - The active release is named in a private pointer file, replaced by
 *   rename when a deploy switches. It is read on every request, so the
 *   first request after a switch runs the new release (PHP reached through
 *   a switched symbolic link was seen to run the old one for 30 seconds or
 *   more on the host).
 * - While a deploy has closed the gate (Laravel's maintenance file in the
 *   shared storage), the site's own 503 page is served, with Retry-After,
 *   and the application is not started.
 * - Every request holds a shared lock on the gate for as long as it runs.
 *   A deploy closes the gate and then takes the lock exclusively, which
 *   waits for the requests already running: no write is in flight when it
 *   backs up or migrates. A request that cannot take the shared lock at
 *   once is answered 503 rather than kept waiting.
 *
 * __TARGET_ROOT__ is replaced with the target's private folder (for
 * example /home/user/apps/staging) when it is installed.
 */

$root = '__TARGET_ROOT__';
$storage = $root.'/shared/storage';

$unavailable = static function (string $why): never {
    http_response_code(503);
    header('Retry-After: 60');
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    header('X-Release-Gate: '.$why);
    echo "<!DOCTYPE html>\n<html lang=\"en\"><meta charset=\"utf-8\"><title>A moment, please</title>",
    '<p>The site is being updated. Please try again in a minute.</p></html>';
    exit;
};

$maintenance = static function () use ($storage, $unavailable): void {
    if (! is_file($storage.'/framework/down')) {
        return;
    }

    // Laravel's own pre-rendered page (artisan down --render), which sends
    // the site's 503 and stops. Should it decline to (no page was rendered,
    // or the address is excepted), the gate is still closed: the
    // application is not started either way.
    if (is_file($storage.'/framework/maintenance.php')) {
        require $storage.'/framework/maintenance.php';
    }

    $unavailable('closed');
};

$maintenance();

// Held until this request ends, when PHP closes the handle.
$GLOBALS['__release_gate'] = @fopen($root.'/shared/locks/gate.lock', 'c');

if ($GLOBALS['__release_gate'] === false || ! flock($GLOBALS['__release_gate'], LOCK_SH | LOCK_NB)) {
    $unavailable('busy');
}

// The gate may have closed while the lock was being taken.
$maintenance();

$release = @file_get_contents($root.'/current');
$release = is_string($release) ? trim($release) : '';

if (preg_match('/^\d{8}T\d{6}Z-[0-9a-f]{12}$/', $release) !== 1 || ! is_file($root.'/releases/'.$release.'/public/index.php')) {
    $unavailable('no-release');
}

$_SERVER['LARAVEL_STORAGE_PATH'] = $_ENV['LARAVEL_STORAGE_PATH'] = $storage;
$__release_index = $root.'/releases/'.$release.'/public/index.php';

unset($root, $storage, $release, $unavailable, $maintenance);

require $__release_index;
