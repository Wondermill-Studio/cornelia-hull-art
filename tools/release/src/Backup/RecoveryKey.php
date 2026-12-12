<?php

declare(strict_types=1);

namespace Release\Backup;

/**
 * The owner's backup recovery key: an X25519 key pair for libsodium's
 * sealed boxes.
 *
 * The public key goes to each target, which uses it to seal every set's
 * key; a target can make a set but never read one. The private key is kept
 * by the owner off every host and out of the application's secrets, in a
 * file of mode 0600 (and a copy wherever the owner keeps recovery
 * material). Without it no set can be restored, so losing it loses every
 * backup.
 */
final readonly class RecoveryKey
{
    private const string HEADER = 'cornelia-hull-art backup recovery key v1';

    private function __construct(public string $publicKey, private ?string $keyPair) {}

    public static function generate(): self
    {
        $pair = sodium_crypto_box_keypair();

        return new self(sodium_crypto_box_publickey($pair), $pair);
    }

    /** A public key as printed by keygen (base64). */
    public static function fromPublic(string $base64): self
    {
        $key = base64_decode(trim($base64), true);

        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new BackupError('That is not a backup public key (32 bytes, base64).');
        }

        return new self($key, null);
    }

    public static function load(string $file): self
    {
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;

        if ($lines === false || count($lines) < 3 || $lines[0] !== self::HEADER
            || ! str_starts_with($lines[1], 'public: ') || ! str_starts_with($lines[2], 'private: ')) {
            throw new BackupError(sprintf('%s is not a backup recovery key file.', $file));
        }

        $public = base64_decode(substr($lines[1], 8), true);
        $pair = base64_decode(substr($lines[2], 9), true);

        if ($public === false || $pair === false || strlen($pair) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES
            || ! hash_equals(sodium_crypto_box_publickey($pair), $public)) {
            throw new BackupError(sprintf('%s is damaged: its two keys do not belong together.', $file));
        }

        return new self($public, $pair);
    }

    /** Writes the key pair to a new file, readable by its owner only. */
    public function save(string $file): void
    {
        if ($this->keyPair === null) {
            throw new BackupError('Only a generated key pair can be saved.');
        }

        $out = @fopen($file, 'xb');

        if ($out === false) {
            throw new BackupError(sprintf('Cannot create %s: it exists or its folder is not writable.', $file));
        }

        // The mode is set before any key byte is written.
        chmod($file, 0600);
        $contents = self::HEADER."\npublic: ".$this->publicBase64()."\nprivate: ".base64_encode($this->keyPair)."\n";
        $written = fwrite($out, $contents);
        fclose($out);
        sodium_memzero($contents);

        if ($written === false) {
            @unlink($file);

            throw new BackupError(sprintf('Could not write %s.', $file));
        }
    }

    public function publicBase64(): string
    {
        return base64_encode($this->publicKey);
    }

    /** Names the key in a set without revealing anything: SHA-256 of the public key. */
    public function fingerprint(): string
    {
        return hash('sha256', $this->publicKey);
    }

    public function seal(string $setKey): string
    {
        return sodium_crypto_box_seal($setKey, $this->publicKey);
    }

    public function open(string $sealed): string
    {
        if ($this->keyPair === null) {
            throw new BackupError('Opening a set needs the private recovery key.');
        }

        $key = sodium_crypto_box_seal_open($sealed, $this->keyPair);

        if ($key === false) {
            throw new BackupError('The set\'s key does not open with this recovery key.');
        }

        return $key;
    }
}
