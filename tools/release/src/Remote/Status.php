<?php

declare(strict_types=1);

namespace Release\Remote;

use Release\Backup\RecoveryKey;
use Release\Host\Pointer;
use Release\Operation\Journal;
use Release\Operation\Lock;
use Release\Operation\LockHeld;
use Release\Operation\Recovery;
use Throwable;

/**
 * What a target holds, read without changing anything: whether it is
 * installed, the active and kept releases, the gate and the lock, the
 * journal's last records and what recovery would say of them, the
 * database's mark and migration ledger, the recovery key's fingerprint,
 * backups (finished, and unfinished ones apart), what interrupted
 * operations left behind, the dump client, disk headroom and the PHP it
 * runs. Of the settings file only SITE_TARGET is reported.
 */
final class Status
{
    /** @return array<string, mixed> */
    public static function read(Target $target): array
    {
        $layout = $target->layout;
        $installed = is_dir($layout->root.'/releases') && is_file($layout->env());
        $status = [
            'target' => $target->name,
            'installed' => $installed,
            'root_exists' => is_dir($layout->root),
            'public_exists' => is_dir($layout->public),
            'front_controller' => str_contains((string) @file_get_contents($layout->public.'/index.php'), 'CorneliaHull.com: the fixed front controller'),
            'php' => ['version' => PHP_VERSION, 'binary' => $target->php->binary, 'missing_extensions' => array_values(array_filter(['sodium', 'pdo_mysql', 'zlib', 'json', 'mbstring'], fn (string $e) => ! extension_loaded($e)))],
            'disk_free_bytes' => @disk_free_space(is_dir($layout->root) ? $layout->root : dirname($layout->root)) ?: null,
            'dump_client' => Database::dumpClient(),
        ];

        if (! $installed) {
            return $status;
        }

        $status['current'] = (new Pointer($layout))->read();
        $status['releases'] = $target->releases();
        $status['gate_closed'] = $layout->gateClosed();
        $status['lock'] = self::lock($layout->lock('deploy'));

        try {
            $journal = (new Journal($layout->journal()))->read();
            $status['journal'] = ['last' => array_slice($journal['records'], -6), 'torn' => $journal['torn']];
            $status['recovery'] = (new Recovery)->assess($journal);
        } catch (Throwable $error) {
            $status['journal'] = ['error' => $error->getMessage()];
            $status['recovery'] = ['verdict' => Recovery::UNKNOWN, 'operation' => null, 'explanation' => $error->getMessage()];
        }

        try {
            $status['settings_target'] = $target->settingsTarget();
            $database = $target->database();
            $status['database'] = ['marked_as' => $database->marker(), 'applied' => $database->applied()];
        } catch (Throwable $error) {
            $status['database'] = ['error' => $error->getMessage()];
        }

        try {
            $status['recovery_key'] = RecoveryKey::fromPublic((string) @file_get_contents($layout->root.'/shared/recovery.pub'))->fingerprint();
        } catch (Throwable) {
            $status['recovery_key'] = null;
        }

        $status['leftovers'] = Leftovers::find($target);
        $status['settings_previous'] = is_file($layout->env().'.previous');
        $sets = array_values(array_diff(scandir($layout->root.'/shared/backups') ?: [], ['.', '..']));
        $status['backups'] = array_values(array_filter($sets, fn (string $name) => $name[0] !== '.'));
        $status['unfinished_backups'] = array_values(array_map(fn (string $name) => substr($name, strlen('.partial-')), array_filter($sets, fn (string $name) => str_starts_with($name, '.partial-'))));

        return $status;
    }

    /** @return array{held: bool, holder: string|null} */
    private static function lock(string $path): array
    {
        try {
            Lock::acquire($path, 'status')->release();

            return ['held' => false, 'holder' => null];
        } catch (LockHeld $held) {
            return ['held' => true, 'holder' => $held->holder];
        }
    }
}
