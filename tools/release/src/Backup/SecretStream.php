<?php

declare(strict_types=1);

namespace Release\Backup;

use HashContext;

/**
 * Encrypts a stream of bytes with libsodium's secretstream
 * (XChaCha20-Poly1305), in chunks of a fixed size, so memory stays the same
 * whatever is being encrypted.
 *
 * The file is the stream's 24-byte header, then the chunks. Every chunk but
 * the last holds exactly CHUNK bytes of plaintext; the last holds fewer
 * (perhaps none) and carries the FINAL tag. Each chunk is authenticated
 * with additional data that names the set and the member, so a chunk that
 * is changed, dropped, repeated or moved, a file cut short, or a member
 * file swapped with another, fails to decrypt.
 */
final class SecretStream
{
    public const int CHUNK = 65536;

    private const int SEALED = self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    private ?string $state;

    private string $buffer = '';

    private int $plainSize = 0;

    private int $cipherSize = 0;

    private HashContext $plainDigest;

    private HashContext $cipherDigest;

    private bool $finished = false;

    /** @param resource $out */
    public function __construct(private $out, string $key, private readonly string $additional)
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $this->state = $state;
        $this->plainDigest = hash_init('sha256');
        $this->cipherDigest = hash_init('sha256');
        $this->emit($header);
    }

    public function write(string $data): void
    {
        if ($this->finished) {
            throw new BackupError('The encrypted stream is already finished.');
        }

        $this->plainSize += strlen($data);
        hash_update($this->plainDigest, $data);
        $this->buffer .= $data;

        while (strlen($this->buffer) >= self::CHUNK) {
            $this->push(substr($this->buffer, 0, self::CHUNK), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $this->buffer = substr($this->buffer, self::CHUNK);
        }
    }

    /** Encrypts a whole file, a chunk at a time. */
    public function writeFile(string $path): void
    {
        $in = @fopen($path, 'rb');

        if ($in === false) {
            throw new BackupError(sprintf('Cannot read %s.', $path));
        }

        while (! feof($in)) {
            $chunk = fread($in, self::CHUNK);

            if ($chunk === false) {
                fclose($in);

                throw new BackupError(sprintf('Cannot read %s.', $path));
            }

            $this->write($chunk);
        }

        fclose($in);
    }

    /** @return array{size: int, sha256: string, encrypted_size: int, encrypted_sha256: string} */
    public function finish(): array
    {
        $this->push($this->buffer, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->buffer = '';
        $this->finished = true;
        $state = (string) $this->state;
        sodium_memzero($state);
        $this->state = null;

        return [
            'size' => $this->plainSize,
            'sha256' => hash_final($this->plainDigest),
            'encrypted_size' => $this->cipherSize,
            'encrypted_sha256' => hash_final($this->cipherDigest),
        ];
    }

    /**
     * Decrypts a file made by this class, passing each chunk of plaintext to
     * $chunk as it is verified. Throws on the first chunk that fails, and if
     * the file ends before its FINAL chunk or goes on after it.
     *
     * @param  null|callable(string): void  $chunk
     * @return array{size: int, sha256: string}
     */
    public static function decryptFile(string $path, string $key, string $additional, ?callable $chunk = null): array
    {
        $in = @fopen($path, 'rb');

        if ($in === false) {
            throw new BackupError(sprintf('Cannot read %s.', basename($path)));
        }

        try {
            $header = self::read($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);

            if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new BackupError(sprintf('%s is too short to be an encrypted member.', basename($path)));
            }

            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            $digest = hash_init('sha256');
            $size = 0;
            $final = false;

            while (! $final) {
                $sealed = self::read($in, self::SEALED);

                if ($sealed === '') {
                    throw new BackupError(sprintf('%s ends before its last chunk: it was cut short.', basename($path)));
                }

                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed, $additional);

                if ($result === false) {
                    throw new BackupError(sprintf('%s has a chunk that does not decrypt: it was changed, reordered or cut, or this is not its key.', basename($path)));
                }

                [$plain, $tag] = $result;
                $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;

                if (! $final && strlen($plain) !== self::CHUNK) {
                    throw new BackupError(sprintf('%s ends before its last chunk: it was cut short.', basename($path)));
                }

                $size += strlen($plain);
                hash_update($digest, $plain);

                if ($chunk !== null) {
                    $chunk($plain);
                }
            }

            if (self::read($in, 1) !== '') {
                throw new BackupError(sprintf('%s goes on after its last chunk.', basename($path)));
            }

            sodium_memzero($state);

            return ['size' => $size, 'sha256' => hash_final($digest)];
        } finally {
            fclose($in);
        }
    }

    private function push(string $plain, int $tag): void
    {
        if ($this->state === null) {
            throw new BackupError('The encrypted stream is already finished.');
        }

        $this->emit(sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $plain, $this->additional, $tag));
    }

    private function emit(string $bytes): void
    {
        if (fwrite($this->out, $bytes) !== strlen($bytes)) {
            throw new BackupError('The encrypted member could not be written to the disk.');
        }

        $this->cipherSize += strlen($bytes);
        hash_update($this->cipherDigest, $bytes);
    }

    /** @param resource $in */
    private static function read($in, int $length): string
    {
        $data = '';

        while (($missing = $length - strlen($data)) > 0 && ! feof($in)) {
            $chunk = fread($in, $missing);

            if ($chunk === false) {
                break;
            }

            $data .= $chunk;
        }

        return $data;
    }
}
