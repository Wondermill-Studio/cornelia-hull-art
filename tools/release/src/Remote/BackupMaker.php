<?php

declare(strict_types=1);

namespace Release\Remote;

use Release\Backup\BackupSet;
use Release\Backup\RecoveryKey;
use Release\Core\Extractor;
use RuntimeException;
use Throwable;

/**
 * A backup set made on the host while writes are paused: the database
 * dump and the media (shared/storage/app), sealed to the owner's recovery
 * public key (shared/recovery.pub), so the host can make a set and never
 * read one. Then checked without the key (sizes and digests). The
 * plaintext dump exists only for the moment between dump and seal, in a
 * folder of mode 0700 that is removed afterwards whatever happens.
 */
final class BackupMaker
{
    /** @return array{id: string, path: string, files: array<string, array{size: int, sha256: string}>} */
    public static function make(Target $target, string $release): array
    {
        $layout = $target->layout;
        $public = @file_get_contents($layout->root.'/shared/recovery.pub');

        if ($public === false) {
            throw new RuntimeException('The target has no recovery public key (shared/recovery.pub): no backup can be made.');
        }

        $key = RecoveryKey::fromPublic($public);
        self::removeLeftovers($target);
        $id = gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(3));
        $sets = $layout->root.'/shared/backups';

        if (! is_dir($sets) && ! mkdir($sets, 0700) && ! is_dir($sets)) {
            throw new RuntimeException('Cannot make shared/backups.');
        }

        // Sealed beside its place and renamed when checked: a set whose
        // name has no ".partial-" was finished.
        $set = $sets.'/.partial-'.$id;
        $work = $layout->root.'/incoming/backup-'.$id;

        if (! mkdir($work, 0700)) {
            throw new RuntimeException('Cannot make a working folder for the dump.');
        }

        try {
            $dump = $work.'/database.sql.gz';
            $target->database()->dump($dump);
            BackupSet::seal($set, $key, $dump, $layout->storage().'/app', BackupSet::contextFromManifest($target->manifest($release)));
            $problems = BackupSet::verify($set);

            if ($problems !== []) {
                throw new RuntimeException("The set does not verify:\n- ".implode("\n- ", $problems));
            }
        } catch (Throwable $error) {
            Extractor::remove($set);

            throw $error;
        } finally {
            Extractor::remove($work);
        }

        if (! rename($set, $sets.'/'.$id)) {
            Extractor::remove($set);

            throw new RuntimeException('Could not put the backup set in place.');
        }

        $set = $sets.'/'.$id;
        $files = [];

        foreach (scandir($set) ?: [] as $name) {
            if (is_file($set.'/'.$name)) {
                $files[$name] = ['size' => (int) filesize($set.'/'.$name), 'sha256' => (string) hash_file('sha256', $set.'/'.$name)];
            }
        }

        return ['id' => $id, 'path' => $set, 'files' => $files];
    }

    /**
     * Removes the working folders of backups that were interrupted (a
     * process killed between dump and seal leaves a plaintext dump there)
     * and sets never finished. Called under the deployment lock, so no
     * backup is running.
     *
     * @return int how many were removed
     */
    public static function removeLeftovers(Target $target): int
    {
        $removed = 0;

        foreach ([...(glob($target->layout->root.'/incoming/backup-*') ?: []), ...(glob($target->layout->root.'/shared/backups/.partial-*') ?: [])] as $folder) {
            Extractor::remove($folder);
            $removed++;
        }

        return $removed;
    }
}
