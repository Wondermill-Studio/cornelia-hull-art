<?php

declare(strict_types=1);

namespace Release\Backup;

use JsonException;
use Release\Core\ArchiveError;
use Release\Core\Extractor;
use Release\Core\Limits;
use Release\Core\Manifest;
use Release\Core\PathRules;
use Release\Core\TarWriter;
use Throwable;

/**
 * A backup set: a target's database dump and media, encrypted for the
 * owner's recovery key, in a folder of its own.
 *
 *     set.json       plaintext: what can be checked without the key
 *     contents.enc   encrypted: the inner manifest
 *     database.enc   encrypted: the dump, as given
 *     media.enc      encrypted: the media folder as one uncompressed ustar archive
 *
 * Each set has its own random key, which encrypts every member with
 * secretstream and is itself sealed (crypto_box_seal) to the recovery
 * public key. set.json holds only what is safe to show and needed before
 * the key is at hand: the set's id and capture time, the key's
 * fingerprint and the sealed key, the release and migration inventory it
 * was taken with (public in the repository), and each encrypted file's
 * size and SHA-256, so a copy can be checked after transfer. The sizes and
 * digests of the plaintext, the dump's file name and the media's file
 * count are inside contents.enc. With the key, the plaintext fields of
 * set.json are compared with their authenticated copies there, so editing
 * set.json is detected; without the key it is not.
 *
 * Media files are archived with modes 0644 (or 0755 if executable) and
 * folders 0755, and the capture time as every file's time: the database
 * holds the timestamps that matter, and a restore gives the files the
 * modes the site writes. A link or special file in the media folder stops
 * the backup rather than being skipped.
 */
final class BackupSet
{
    public const string FORMAT = 'cornelia-hull-art-backup';

    public const int VERSION = 1;

    private const string OUTER = 'set.json';

    private const string INNER = 'contents.enc';

    private const array MEMBERS = ['database' => 'database.enc', 'media' => 'media.enc'];

    /** Media can be large: limits for unpacking it (ustar holds files up to 8 GiB). */
    public static function mediaLimits(): Limits
    {
        return new Limits(maxEntries: 5_000_000, maxBytes: 4 * 1024 ** 4, maxFileBytes: 8 ** 11 - 1);
    }

    /**
     * @param  array{release?: array{name: string, commit: string}|null, migrations?: list<array{path: string, sha256: string}>|null, created?: int}  $context
     */
    public static function seal(string $setDir, RecoveryKey $recipient, ?string $dump, ?string $media, array $context = []): void
    {
        if ($dump === null && $media === null) {
            throw new BackupError('A backup needs a database dump, a media folder or both.');
        }

        if ($dump !== null && (! is_file($dump) || is_link($dump))) {
            throw new BackupError(sprintf('The dump %s is not a regular file.', $dump));
        }

        if ($media !== null && (! is_dir($media) || is_link($media))) {
            throw new BackupError(sprintf('The media folder %s is not a folder.', $media));
        }

        if (file_exists($setDir) || is_link($setDir)) {
            throw new BackupError(sprintf('%s already exists; a set is written to a new folder.', $setDir));
        }

        if (! @mkdir($setDir, 0700) || ! chmod($setDir, 0700)) {
            throw new BackupError(sprintf('Cannot create %s.', $setDir));
        }

        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $set = bin2hex(random_bytes(16));
        $created = $context['created'] ?? time();
        $release = $context['release'] ?? null;
        $migrations = $context['migrations'] ?? null;

        try {
            $members = [];

            if ($dump !== null) {
                $result = self::encryptTo($setDir, self::MEMBERS['database'], $key, $set, fn (SecretStream $stream) => $stream->writeFile($dump));
                $members[] = ['name' => 'database', 'original' => basename($dump), ...$result];
            }

            if ($media !== null) {
                $files = 0;
                $result = self::encryptTo($setDir, self::MEMBERS['media'], $key, $set, function (SecretStream $stream) use ($media, $created, &$files) {
                    $files = self::archiveMedia($media, $created, $stream);
                });
                $members[] = ['name' => 'media', 'files' => $files, ...$result];
            }

            $inner = self::json([
                'set' => $set,
                'created' => gmdate('Y-m-d\TH:i:s\Z', $created),
                'release' => $release,
                'migrations' => $migrations,
                'members' => $members,
            ]);
            $innerResult = self::encryptTo($setDir, self::INNER, $key, $set, fn (SecretStream $stream) => $stream->write($inner));

            $files = [['file' => self::INNER, 'size' => $innerResult['encrypted_size'], 'sha256' => $innerResult['encrypted_sha256']]];

            foreach ($members as $member) {
                $files[] = ['file' => self::MEMBERS[$member['name']], 'size' => $member['encrypted_size'], 'sha256' => $member['encrypted_sha256']];
            }

            $outer = self::json([
                'format' => self::FORMAT,
                'version' => self::VERSION,
                'set' => $set,
                'created' => gmdate('Y-m-d\TH:i:s\Z', $created),
                'key' => ['fingerprint' => $recipient->fingerprint(), 'sealed' => base64_encode($recipient->seal($key))],
                'cipher' => ['name' => 'crypto_secretstream_xchacha20poly1305', 'chunk' => SecretStream::CHUNK],
                'release' => $release,
                'migrations' => $migrations,
                'files' => $files,
            ]);

            // set.json is written last: a set without it is incomplete.
            self::writeNew($setDir.'/'.self::OUTER, $outer, 0644);
        } catch (Throwable $error) {
            Extractor::remove($setDir);

            throw $error instanceof BackupError || $error instanceof ArchiveError ? $error : new BackupError('The backup failed: '.$error->getMessage(), 0, $error);
        } finally {
            sodium_memzero($key);
        }
    }

    /**
     * Checks a set. Without a key: its structure, and each file's size and
     * SHA-256 against set.json (a transfer check). With the private key:
     * also opens the set's key, decrypts every chunk of every member,
     * writing nothing, and checks each member's size and SHA-256 and the
     * plaintext fields of set.json against the authenticated inner manifest.
     *
     * @return list<string> the problems found; none means the set passed
     */
    public static function verify(string $setDir, ?RecoveryKey $key = null): array
    {
        try {
            $outer = self::readOuter($setDir);
        } catch (BackupError $error) {
            return [$error->getMessage()];
        }

        $problems = self::checkFiles($setDir, $outer);

        if ($key === null || $problems !== []) {
            return $problems;
        }

        try {
            self::withInner($setDir, $outer, $key, function (array $inner, string $setKey) use ($setDir, $outer, &$problems) {
                foreach ($inner['members'] as $member) {
                    try {
                        $result = SecretStream::decryptFile($setDir.'/'.self::MEMBERS[$member['name']], $setKey, self::additional($outer['set'], self::MEMBERS[$member['name']]));

                        if ($result['size'] !== $member['size'] || ! hash_equals($member['sha256'], $result['sha256'])) {
                            $problems[] = sprintf('The %s decrypts, but not to what was backed up.', $member['name']);
                        }
                    } catch (BackupError $error) {
                        $problems[] = $error->getMessage();
                    }
                }
            });
        } catch (BackupError $error) {
            $problems[] = $error->getMessage();
        }

        return $problems;
    }

    /**
     * Restores a set into a folder that must not exist: the dump as a file
     * of mode 0600 under its original name, and the media unpacked into
     * media/ (validated in full before anything is unpacked). Nothing is
     * loaded into a database. If anything fails, the folder is removed.
     *
     * @return array{dump: string|null, media: string|null}
     */
    public static function restore(string $setDir, RecoveryKey $key, string $destination): array
    {
        $problems = self::verify($setDir, $key);

        if ($problems !== []) {
            throw new BackupError("The set did not pass verification, so nothing was restored:\n- ".implode("\n- ", $problems));
        }

        if (file_exists($destination) || is_link($destination)) {
            throw new BackupError(sprintf('%s already exists; a set is restored into a new folder.', $destination));
        }

        if (! @mkdir($destination, 0700) || ! chmod($destination, 0700)) {
            throw new BackupError(sprintf('Cannot create %s.', $destination));
        }

        $outer = self::readOuter($setDir);
        $restored = ['dump' => null, 'media' => null];

        try {
            self::withInner($setDir, $outer, $key, function (array $inner, string $setKey) use ($setDir, $outer, $destination, &$restored) {
                foreach ($inner['members'] as $member) {
                    $file = self::MEMBERS[$member['name']];
                    $name = $member['name'] === 'database' ? self::safeName((string) $member['original']) : '.media.tar';
                    $target = $destination.'/'.$name;
                    $out = @fopen($target, 'xb');

                    if ($out === false) {
                        throw new BackupError(sprintf('Cannot create %s.', $target));
                    }

                    chmod($target, 0600);

                    try {
                        $result = SecretStream::decryptFile($setDir.'/'.$file, $setKey, self::additional($outer['set'], $file), function (string $plain) use ($out) {
                            if (fwrite($out, $plain) !== strlen($plain)) {
                                throw new BackupError('The restore could not be written to the disk.');
                            }
                        });
                    } finally {
                        fclose($out);
                    }

                    if ($result['size'] !== $member['size'] || ! hash_equals($member['sha256'], $result['sha256'])) {
                        throw new BackupError(sprintf('The %s changed while it was being restored.', $member['name']));
                    }

                    if ($member['name'] === 'database') {
                        $restored['dump'] = $target;

                        continue;
                    }

                    (new Extractor(self::mediaLimits(), compressed: false))->extract($target, $destination.'/media');
                    unlink($target);
                    $restored['media'] = $destination.'/media';
                }
            });
        } catch (Throwable $error) {
            Extractor::remove($destination);

            throw $error instanceof BackupError || $error instanceof ArchiveError ? $error : new BackupError('The restore failed: '.$error->getMessage(), 0, $error);
        }

        return $restored;
    }

    /** @return int the number of files archived */
    private static function archiveMedia(string $root, int $mtime, SecretStream $stream): int
    {
        $writer = new TarWriter(fn (string $bytes) => $stream->write($bytes), $mtime, compress: false);
        $files = 0;
        $walk = function (string $relative) use (&$walk, $root, $writer, &$files): void {
            $names = scandir($relative === '' ? $root : $root.'/'.$relative);

            if ($names === false) {
                throw new BackupError(sprintf('Cannot read the media folder %s.', $relative === '' ? '.' : $relative));
            }

            sort($names, SORT_STRING);

            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }

                $path = $relative === '' ? $name : $relative.'/'.$name;
                $full = $root.'/'.$path;

                if (is_link($full)) {
                    throw new BackupError(sprintf('The media holds a symbolic link, %s; a backup holds none.', PathRules::quote($path)));
                }

                if (is_dir($full)) {
                    $writer->addDirectory($path);
                    $walk($path);
                } elseif (is_file($full)) {
                    $writer->addFile($path, $full, (fileperms($full) & 0100) !== 0 ? 0755 : 0644);
                    $files++;
                } else {
                    throw new BackupError(sprintf('The media holds %s, which is neither a file nor a folder.', PathRules::quote($path)));
                }
            }
        };

        $walk('');
        $writer->close();

        return $files;
    }

    /**
     * @param  callable(SecretStream): void  $fill
     * @return array{size: int, sha256: string, encrypted_size: int, encrypted_sha256: string}
     */
    private static function encryptTo(string $setDir, string $file, string $key, string $set, callable $fill): array
    {
        $partial = $setDir.'/'.$file.'.partial';
        $out = @fopen($partial, 'xb');

        if ($out === false) {
            throw new BackupError(sprintf('Cannot create %s.', $partial));
        }

        chmod($partial, 0600);

        try {
            $stream = new SecretStream($out, $key, self::additional($set, $file));
            $fill($stream);
            $result = $stream->finish();
        } finally {
            fclose($out);
        }

        if (! rename($partial, $setDir.'/'.$file)) {
            throw new BackupError(sprintf('Cannot move %s into place.', $file));
        }

        return $result;
    }

    /** Binds every chunk to its set and its file. */
    private static function additional(string $set, string $file): string
    {
        return self::FORMAT.' v'.self::VERSION.' '.$set.' '.$file;
    }

    /**
     * @param  array{set: string, created: string, release: mixed, migrations: mixed, files: list<array{file: string, size: int, sha256: string}>, key: array{fingerprint: string, sealed: string}}  $outer
     * @param  callable(array{members: list<array{name: string, size: int, sha256: string, encrypted_sha256: string, original: string|null}>}, string): void  $use
     */
    private static function withInner(string $setDir, array $outer, RecoveryKey $key, callable $use): void
    {
        if (! hash_equals($outer['key']['fingerprint'], $key->fingerprint())) {
            throw new BackupError('This set was made for a different recovery key.');
        }

        $sealed = base64_decode($outer['key']['sealed'], true);
        $setKey = $key->open($sealed === false ? '' : $sealed);

        try {
            $json = '';
            SecretStream::decryptFile($setDir.'/'.self::INNER, $setKey, self::additional($outer['set'], self::INNER), function (string $plain) use (&$json) {
                $json .= $plain;

                if (strlen($json) > 32 * 1024 ** 2) {
                    throw new BackupError('The set\'s inner manifest is too large.');
                }
            });

            $inner = self::readInner($json);

            foreach (['set', 'created', 'release', 'migrations'] as $field) {
                if ($inner[$field] !== $outer[$field]) {
                    throw new BackupError(sprintf('set.json was changed: its %s does not match the encrypted record.', $field));
                }
            }

            $listed = array_column(array_slice($outer['files'], 1), 'sha256', 'file');
            $recorded = [];

            foreach ($inner['members'] as $member) {
                $recorded[self::MEMBERS[$member['name']]] = $member['encrypted_sha256'];
            }

            if ($listed != $recorded) {
                throw new BackupError('set.json was changed: its list of members does not match the encrypted record.');
            }

            $use($inner, $setKey);
        } finally {
            sodium_memzero($setKey);
        }
    }

    /** @return array{format: string, version: int, set: string, created: string, key: array{fingerprint: string, sealed: string}, cipher: mixed, release: mixed, migrations: mixed, files: list<array{file: string, size: int, sha256: string}>} */
    private static function readOuter(string $setDir): array
    {
        $file = $setDir.'/'.self::OUTER;

        if (! is_file($file)) {
            throw new BackupError('The set has no set.json: it is not a set, or it was not finished.');
        }

        $data = self::decode((string) file_get_contents($file), 'set.json');
        $expected = ['format', 'version', 'set', 'created', 'key', 'cipher', 'release', 'migrations', 'files'];

        if (array_keys($data) !== $expected || $data['format'] !== self::FORMAT || $data['version'] !== self::VERSION
            || ! is_string($data['set']) || preg_match('/^[0-9a-f]{32}$/', $data['set']) !== 1
            || ! is_string($data['created'])
            || ! is_array($data['key']) || array_keys($data['key']) !== ['fingerprint', 'sealed']
            || ! is_string($data['key']['fingerprint']) || ! is_string($data['key']['sealed'])
            || $data['cipher'] !== ['name' => 'crypto_secretstream_xchacha20poly1305', 'chunk' => SecretStream::CHUNK]
            || ! is_array($data['files']) || ! array_is_list($data['files']) || $data['files'] === []) {
            throw new BackupError('set.json is not a version '.self::VERSION.' backup set description.');
        }

        $files = [];

        foreach ($data['files'] as $index => $entry) {
            $allowed = $index === 0 ? [self::INNER] : array_values(self::MEMBERS);

            if (! is_array($entry) || array_keys($entry) !== ['file', 'size', 'sha256'] || ! in_array($entry['file'], $allowed, true)
                || ! is_int($entry['size']) || ! is_string($entry['sha256']) || preg_match('/^[0-9a-f]{64}$/', $entry['sha256']) !== 1
                || isset($files[$entry['file']])) {
                throw new BackupError('set.json lists its files wrongly.');
            }

            $files[$entry['file']] = ['file' => $entry['file'], 'size' => $entry['size'], 'sha256' => $entry['sha256']];
        }

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'set' => $data['set'],
            'created' => $data['created'],
            'key' => ['fingerprint' => $data['key']['fingerprint'], 'sealed' => $data['key']['sealed']],
            'cipher' => $data['cipher'],
            'release' => $data['release'],
            'migrations' => $data['migrations'],
            'files' => array_values($files),
        ];
    }

    /** @return array{set: mixed, created: mixed, release: mixed, migrations: mixed, members: list<array{name: string, size: int, sha256: string, encrypted_sha256: string, original: string|null}>} */
    private static function readInner(string $json): array
    {
        $data = self::decode($json, 'the inner manifest');

        if (array_keys($data) !== ['set', 'created', 'release', 'migrations', 'members'] || ! is_array($data['members']) || ! array_is_list($data['members'])) {
            throw new BackupError('The set\'s inner manifest is malformed.');
        }

        $members = [];

        foreach ($data['members'] as $member) {
            if (! is_array($member) || ! in_array($member['name'] ?? null, array_keys(self::MEMBERS), true)
                || ! is_int($member['size'] ?? null) || ! is_string($member['sha256'] ?? null) || ! is_string($member['encrypted_sha256'] ?? null)) {
                throw new BackupError('A member in the set\'s inner manifest is malformed.');
            }

            $members[] = [
                'name' => $member['name'],
                'size' => $member['size'],
                'sha256' => $member['sha256'],
                'encrypted_sha256' => $member['encrypted_sha256'],
                'original' => is_string($member['original'] ?? null) ? $member['original'] : null,
            ];
        }

        return ['set' => $data['set'], 'created' => $data['created'], 'release' => $data['release'], 'migrations' => $data['migrations'], 'members' => $members];
    }

    /**
     * @param  array{files: list<array{file: string, size: int, sha256: string}>}  $outer
     * @return list<string>
     */
    private static function checkFiles(string $setDir, array $outer): array
    {
        $problems = [];
        $listed = [self::OUTER => true];

        foreach ($outer['files'] as $entry) {
            $listed[$entry['file']] = true;
            $path = $setDir.'/'.$entry['file'];

            if (! is_file($path) || is_link($path)) {
                $problems[] = sprintf('%s is missing.', $entry['file']);
            } elseif (filesize($path) !== $entry['size'] || ! hash_equals($entry['sha256'], (string) hash_file('sha256', $path))) {
                $problems[] = sprintf('%s is not the file that was written: its size or SHA-256 differs.', $entry['file']);
            }
        }

        foreach (scandir($setDir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && ! isset($listed[$name])) {
                $problems[] = sprintf('%s is in the set folder but not in set.json.', $name);
            }
        }

        return $problems;
    }

    private static function safeName(string $original): string
    {
        return $original !== '' && ! str_contains($original, '/') && PathRules::problem($original) === null && $original !== '.media.tar' && $original !== 'media'
            ? $original
            : 'database.dump';
    }

    /** @return array<string, mixed> */
    private static function decode(string $json, string $what): array
    {
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BackupError($what.' is not valid JSON.');
        }

        if (! is_array($data)) {
            throw new BackupError($what.' is not a JSON object.');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    private static function writeNew(string $file, string $contents, int $mode): void
    {
        $partial = $file.'.partial';
        $out = @fopen($partial, 'xb');

        if ($out === false || fwrite($out, $contents) !== strlen($contents) || ! fclose($out) || ! chmod($partial, $mode) || ! rename($partial, $file)) {
            throw new BackupError(sprintf('Cannot write %s.', basename($file)));
        }
    }

    /**
     * The release and migration inventory a set was taken with, from the
     * release manifest of the release that was active.
     *
     * @return array{release: array{name: string, commit: string}, migrations: list<array{path: string, sha256: string}>}
     */
    public static function contextFromManifest(Manifest $manifest): array
    {
        return ['release' => ['name' => $manifest->releaseName(), 'commit' => $manifest->commit], 'migrations' => $manifest->migrations];
    }
}
