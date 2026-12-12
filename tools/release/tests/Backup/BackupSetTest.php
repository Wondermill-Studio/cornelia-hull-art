<?php

declare(strict_types=1);

namespace Release\Tests\Backup;

use PHPUnit\Framework\TestCase;
use Release\Backup\BackupError;
use Release\Backup\BackupSet;
use Release\Backup\RecoveryKey;
use Release\Backup\SecretStream;
use Release\Tests\Support;

final class BackupSetTest extends TestCase
{
    private const int SEALED_CHUNK = SecretStream::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    private const int HEADER = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;

    private RecoveryKey $key;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = Support::tempDir();
        $this->key = RecoveryKey::generate();
        $this->key->save($this->dir.'/recovery.key');
        $this->key = RecoveryKey::load($this->dir.'/recovery.key');
    }

    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    /**
     * A dump and a media folder whose files cross chunk boundaries in every way.
     *
     * @return array{string, string}
     */
    private function sources(): array
    {
        $dump = $this->dir.'/cornelia.sql.gz';
        file_put_contents($dump, random_bytes(3 * SecretStream::CHUNK + 1234));

        $media = $this->dir.'/media';
        Support::tree($media, [
            'photographs/12/original.jpg' => random_bytes(150_000),
            'photographs/12/2400.webp' => random_bytes(SecretStream::CHUNK),
            'photographs/13/empty.txt' => '',
            'pages/' => '',
            'private.jpg' => 'mode 0600 at the source',
        ]);
        chmod($media.'/private.jpg', 0600);

        return [$dump, $media];
    }

    private function seal(string $name = 'set', ?RecoveryKey $key = null): string
    {
        [$dump, $media] = $this->sources();
        $set = $this->dir.'/'.$name;
        BackupSet::seal($set, $key ?? RecoveryKey::fromPublic($this->key->publicBase64()), $dump, $media, [
            'release' => ['name' => '20261212T053521Z-1bc704795448', 'commit' => str_repeat('a', 64)],
            'migrations' => [['path' => 'database/migrations/a.php', 'sha256' => str_repeat('b', 64)]],
        ]);

        return $set;
    }

    /** Rewrites a set file and makes set.json agree with it, as someone who knows the format would. */
    private function replace(string $set, string $file, string $bytes): void
    {
        file_put_contents($set.'/'.$file, $bytes);
        $outer = json_decode((string) file_get_contents($set.'/set.json'), true);

        foreach ($outer['files'] as &$entry) {
            if ($entry['file'] === $file) {
                $entry['size'] = strlen($bytes);
                $entry['sha256'] = hash('sha256', $bytes);
            }
        }

        file_put_contents($set.'/set.json', json_encode($outer));
    }

    /** @param list<string> $problems */
    private function assertProblem(string $expected, array $problems): void
    {
        $this->assertNotEmpty(array_filter($problems, fn (string $problem) => str_contains($problem, $expected)), "Expected \"{$expected}\"; got:\n".implode("\n", $problems));
    }

    public function test_a_set_verifies_and_restores_to_what_was_sealed(): void
    {
        [$dump, $media] = $this->sources();
        $set = $this->seal();

        $this->assertSame([], BackupSet::verify($set));
        $this->assertSame([], BackupSet::verify($set, $this->key));

        $restored = BackupSet::restore($set, $this->key, $this->dir.'/restored');

        $this->assertSame($this->dir.'/restored/cornelia.sql.gz', $restored['dump']);
        $this->assertSame(0600, fileperms((string) $restored['dump']) & 0777);
        $this->assertFileDoesNotExist($this->dir.'/restored/.media.tar');

        // sources() wrote new random bytes; compare with the set's own sources instead.
        $this->assertSame(filesize($dump), filesize((string) $restored['dump']));
        $this->assertDirectoryExists($this->dir.'/restored/media/pages');
        $this->assertSame('', file_get_contents($this->dir.'/restored/media/photographs/13/empty.txt'));
        $this->assertSame(0644, fileperms($this->dir.'/restored/media/private.jpg') & 0777);
    }

    public function test_restored_bytes_match_the_sources_exactly(): void
    {
        $dump = $this->dir.'/dump.sql';
        $media = $this->dir.'/m';
        file_put_contents($dump, $sql = random_bytes(200_000));
        Support::tree($media, ['a/b.jpg' => $photo = random_bytes(140_000)]);
        BackupSet::seal($this->dir.'/s', $this->key, $dump, $media);

        BackupSet::restore($this->dir.'/s', $this->key, $this->dir.'/r');

        $this->assertSame($sql, file_get_contents($this->dir.'/r/dump.sql'));
        $this->assertSame($photo, file_get_contents($this->dir.'/r/media/a/b.jpg'));
    }

    public function test_nothing_sensitive_is_in_plaintext(): void
    {
        $set = $this->seal();
        $outer = (string) file_get_contents($set.'/set.json');

        $this->assertStringNotContainsString('cornelia.sql.gz', $outer);
        $this->assertStringNotContainsString('photographs', $outer);
        $this->assertStringNotContainsString($this->key->publicBase64(), $outer);
        $this->assertSame(['contents.enc', 'database.enc', 'media.enc', 'set.json'], array_values(array_diff(scandir($set) ?: [], ['.', '..'])));
        $this->assertSame(0700, fileperms($set) & 0777);
        $this->assertSame(0600, fileperms($set.'/media.enc') & 0777);
    }

    public function test_another_key_cannot_open_it(): void
    {
        $set = $this->seal();
        $other = RecoveryKey::generate();

        $this->assertProblem('different recovery key', BackupSet::verify($set, $other));

        $outer = json_decode((string) file_get_contents($set.'/set.json'), true);
        $outer['key']['fingerprint'] = $other->fingerprint();
        file_put_contents($set.'/set.json', json_encode($outer));

        $this->assertProblem('does not open with this recovery key', BackupSet::verify($set, $other));
    }

    public function test_a_flipped_byte_is_found_with_and_without_the_key(): void
    {
        $set = $this->seal();
        $bytes = (string) file_get_contents($set.'/media.enc');
        $bytes[self::HEADER + 1000] = chr(ord($bytes[self::HEADER + 1000]) ^ 1);
        file_put_contents($set.'/media.enc', $bytes);

        $this->assertProblem('media.enc is not the file that was written', BackupSet::verify($set));

        // Someone who also rewrites set.json passes the check without the
        // key, but not the encrypted record of each member's digest.
        $this->replace($set, 'media.enc', $bytes);
        $this->assertSame([], BackupSet::verify($set));
        $this->assertProblem('list of members does not match', BackupSet::verify($set, $this->key));
    }

    public function test_a_shortened_or_reordered_member_is_found_with_the_key(): void
    {
        $set = $this->seal();
        $bytes = (string) file_get_contents($set.'/database.enc');
        $header = substr($bytes, 0, self::HEADER);
        $chunks = str_split(substr($bytes, self::HEADER), self::SEALED_CHUNK);
        [$chunks[1], $chunks[2]] = [$chunks[2], $chunks[1]];

        foreach ([substr($bytes, 0, self::HEADER + 2 * self::SEALED_CHUNK), substr($bytes, 0, -10), $header.implode('', $chunks)] as $forged) {
            $this->replace($set, 'database.enc', $forged);
            $this->assertProblem('list of members does not match', BackupSet::verify($set, $this->key));
        }
    }

    public function test_a_member_from_another_set_is_found(): void
    {
        $first = $this->seal('first');
        $second = $this->seal('second');
        $this->replace($second, 'media.enc', (string) file_get_contents($first.'/media.enc'));

        $problems = BackupSet::verify($second, $this->key);

        $this->assertNotSame([], $problems);
    }

    public function test_a_changed_set_description_is_found_with_the_key(): void
    {
        $set = $this->seal();
        $outer = json_decode((string) file_get_contents($set.'/set.json'), true);
        $outer['release']['name'] = '20991231T000000Z-000000000000';
        file_put_contents($set.'/set.json', json_encode($outer));

        $this->assertSame([], BackupSet::verify($set));
        $this->assertProblem('set.json was changed: its release', BackupSet::verify($set, $this->key));

        file_put_contents($set.'/set.json', '{"format":');
        $this->assertProblem('not valid JSON', BackupSet::verify($set));
    }

    public function test_a_missing_or_unexpected_file_is_found(): void
    {
        $set = $this->seal();
        unlink($set.'/database.enc');
        file_put_contents($set.'/notes.txt', 'x');

        $problems = BackupSet::verify($set);

        $this->assertProblem('database.enc is missing', $problems);
        $this->assertProblem('notes.txt is in the set folder but not in set.json', $problems);
    }

    public function test_a_member_removed_from_set_json_is_found_with_the_key(): void
    {
        $set = $this->seal();
        $outer = json_decode((string) file_get_contents($set.'/set.json'), true);
        $outer['files'] = array_values(array_filter($outer['files'], fn ($entry) => $entry['file'] !== 'database.enc'));
        file_put_contents($set.'/set.json', json_encode($outer));
        unlink($set.'/database.enc');

        $this->assertSame([], BackupSet::verify($set));
        $this->assertProblem('list of members does not match', BackupSet::verify($set, $this->key));
    }

    public function test_restore_needs_a_new_folder_and_leaves_nothing_when_it_fails(): void
    {
        $set = $this->seal();
        mkdir($this->dir.'/existing');

        try {
            BackupSet::restore($set, $this->key, $this->dir.'/existing');
            $this->fail('A restore went into an existing folder.');
        } catch (BackupError $error) {
            $this->assertStringContainsString('already exists', $error->getMessage());
        }

        $bytes = (string) file_get_contents($set.'/media.enc');
        $this->replace($set, 'media.enc', substr($bytes, 0, -1));

        try {
            BackupSet::restore($set, $this->key, $this->dir.'/new');
            $this->fail('A damaged set was restored.');
        } catch (BackupError $error) {
            $this->assertStringContainsString('nothing was restored', $error->getMessage());
        }

        $this->assertFileDoesNotExist($this->dir.'/new');
    }

    public function test_sealing_refuses_a_link_in_the_media_and_leaves_no_set(): void
    {
        [$dump, $media] = $this->sources();
        symlink('/etc/passwd', $media.'/passwd');

        try {
            BackupSet::seal($this->dir.'/set', $this->key, $dump, $media);
            $this->fail('A link was backed up.');
        } catch (BackupError $error) {
            $this->assertStringContainsString('symbolic link', $error->getMessage());
        }

        $this->assertFileDoesNotExist($this->dir.'/set');
    }

    public function test_sealing_refuses_an_existing_folder_and_needs_something_to_seal(): void
    {
        mkdir($this->dir.'/set');

        try {
            BackupSet::seal($this->dir.'/set', $this->key, $this->sources()[0], null);
            $this->fail('A set was written into an existing folder.');
        } catch (BackupError $error) {
            $this->assertStringContainsString('already exists', $error->getMessage());
        }

        $this->expectExceptionMessage('needs a database dump, a media folder or both');
        BackupSet::seal($this->dir.'/other', $this->key, null, null);
    }

    public function test_memory_stays_small_for_a_large_photograph(): void
    {
        $media = $this->dir.'/large';
        mkdir($media);
        $photo = fopen($media.'/original.tif', 'wb');
        $this->assertNotFalse($photo);
        ftruncate($photo, 200 * 1024 ** 2);
        fclose($photo);

        $dump = $this->dir.'/dump.sql';
        file_put_contents($dump, 'SELECT 1;');

        gc_collect_cycles();
        $base = memory_get_usage();
        memory_reset_peak_usage();

        BackupSet::seal($this->dir.'/large-set', $this->key, $dump, $media);
        $sealPeak = memory_get_peak_usage() - $base;

        memory_reset_peak_usage();
        $problems = BackupSet::verify($this->dir.'/large-set', $this->key);
        $verifyPeak = memory_get_peak_usage() - $base;

        $this->assertSame([], $problems);
        fwrite(STDERR, sprintf("\n[large photograph: 200 MiB; peak above baseline: seal %.1f MiB, verify %.1f MiB]\n", $sealPeak / 1024 ** 2, $verifyPeak / 1024 ** 2));
        $this->assertLessThan(32 * 1024 ** 2, $sealPeak);
        $this->assertLessThan(32 * 1024 ** 2, $verifyPeak);
        $this->assertGreaterThan(200 * 1024 ** 2, filesize($this->dir.'/large-set/media.enc'));
    }
}
