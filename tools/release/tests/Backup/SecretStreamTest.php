<?php

declare(strict_types=1);

namespace Release\Tests\Backup;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Release\Backup\BackupError;
use Release\Backup\SecretStream;
use Release\Tests\Support;

/** The chunk-level authentication on its own, below the set's records. */
final class SecretStreamTest extends TestCase
{
    private const int SEALED = SecretStream::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    private const int HEADER = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;

    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    /** @return array{string, string, string} file, key, plaintext */
    private static function encrypted(string $plain): array
    {
        $file = Support::tempDir().'/member.enc';
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $out = fopen($file, 'xb');
        self::assertNotFalse($out);
        $stream = new SecretStream($out, $key, 'set-1 member');

        foreach (str_split($plain, 1000) as $piece) {
            $stream->write($piece);
        }

        $stream->finish();
        fclose($out);

        return [$file, $key, $plain];
    }

    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'empty' => [0];
        yield 'one byte' => [1];
        yield 'exactly one chunk' => [SecretStream::CHUNK];
        yield 'one chunk and one byte' => [SecretStream::CHUNK + 1];
        yield 'three chunks and some' => [3 * SecretStream::CHUNK + 777];
    }

    #[DataProvider('sizes')]
    public function test_round_trip_at_every_boundary(int $size): void
    {
        [$file, $key, $plain] = self::encrypted($size < 1 ? '' : random_bytes($size));
        $out = '';

        $result = SecretStream::decryptFile($file, $key, 'set-1 member', function (string $chunk) use (&$out) {
            $out .= $chunk;
        });

        $this->assertSame($plain, $out);
        $this->assertSame(['size' => $size, 'sha256' => hash('sha256', $plain)], $result);
    }

    /** @return iterable<string, array{callable(string): string, string}> */
    public static function tampered(): iterable
    {
        yield 'a flipped byte' => [function (string $b) {
            $b[self::HEADER + 5] = chr(ord($b[self::HEADER + 5]) ^ 0x80);

            return $b;
        }, 'does not decrypt'];
        yield 'cut at a chunk boundary' => [fn (string $b) => substr($b, 0, self::HEADER + 2 * self::SEALED), 'cut short'];
        yield 'cut inside a chunk' => [fn (string $b) => substr($b, 0, -5), 'does not decrypt'];
        yield 'only the header' => [fn (string $b) => substr($b, 0, self::HEADER), 'cut short'];
        yield 'shorter than a header' => [fn (string $b) => substr($b, 0, 10), 'too short'];
        yield 'two chunks swapped' => [function (string $b) {
            $chunks = str_split(substr($b, self::HEADER), self::SEALED);
            [$chunks[0], $chunks[1]] = [$chunks[1], $chunks[0]];

            return substr($b, 0, self::HEADER).implode('', $chunks);
        }, 'does not decrypt'];
        yield 'a chunk dropped' => [function (string $b) {
            $chunks = str_split(substr($b, self::HEADER), self::SEALED);
            unset($chunks[1]);

            return substr($b, 0, self::HEADER).implode('', $chunks);
        }, 'does not decrypt'];
        yield 'a chunk repeated' => [function (string $b) {
            $chunks = str_split(substr($b, self::HEADER), self::SEALED);
            array_splice($chunks, 1, 0, [$chunks[0]]);

            return substr($b, 0, self::HEADER).implode('', $chunks);
        }, 'does not decrypt'];
        yield 'bytes after the end' => [fn (string $b) => $b.'x', 'does not decrypt'];
    }

    /** @param callable(string): string $tamper */
    #[DataProvider('tampered')]
    public function test_tampering_is_refused(callable $tamper, string $reason): void
    {
        [$file, $key] = self::encrypted(random_bytes(3 * SecretStream::CHUNK + 777));
        file_put_contents($file, $tamper((string) file_get_contents($file)));

        $this->expectException(BackupError::class);
        $this->expectExceptionMessage($reason);
        SecretStream::decryptFile($file, $key, 'set-1 member');
    }

    public function test_another_member_or_key_is_refused(): void
    {
        [$file, $key] = self::encrypted('a dump');

        try {
            SecretStream::decryptFile($file, $key, 'set-2 member');
            $this->fail('A member decrypted under another set\'s name.');
        } catch (BackupError $error) {
            $this->assertStringContainsString('does not decrypt', $error->getMessage());
        }

        $this->expectExceptionMessage('does not decrypt');
        SecretStream::decryptFile($file, sodium_crypto_secretstream_xchacha20poly1305_keygen(), 'set-1 member');
    }
}
