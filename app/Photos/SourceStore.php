<?php

namespace App\Photos;

use App\Models\Photograph;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The website's source photographs, on the private `originals` disk
 * (D-039, D-075): kept byte for byte, exactly as uploaded.
 *
 * This class is the only code that touches that disk, and it can only add a
 * new file and read files. There is deliberately no way here to overwrite,
 * move or delete one: not for removing a photograph, replacing it, trashing
 * its piece, regenerating its sizes, or cleaning up. A file found there
 * without a photograph is reported by photos:reconcile for a person to look
 * at, never deleted.
 */
final class SourceStore
{
    public function disk(): Filesystem
    {
        return Storage::disk((string) config('photos.disks.originals'));
    }

    /**
     * Stores a new source from a local file under a new name, then reads it
     * back to check it is the same file. Returns its path on the disk.
     *
     * @throws RuntimeException if the name is taken or the stored copy differs
     */
    public function add(string $localPath, string $extension, string $sha256): string
    {
        $path = now()->format('Y/m').'/'.Str::lower((string) Str::ulid()).'.'.$extension;
        $disk = $this->disk();

        if ($disk->exists($path)) {
            throw new RuntimeException('A source photograph already has this name; nothing was written.');
        }

        $stream = fopen($localPath, 'rb');

        if ($stream === false) {
            throw new RuntimeException('The uploaded file could not be opened.');
        }

        try {
            $disk->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($this->checksumOf($path) !== $sha256) {
            throw new RuntimeException('The stored source photograph does not match the upload.');
        }

        return $path;
    }

    public function exists(Photograph $photo): bool
    {
        return $this->disk()->exists($photo->source_path);
    }

    /**
     * The SHA-256 of the stored file, read in pieces; null if it is missing.
     */
    public function checksum(Photograph $photo): ?string
    {
        return $this->checksumOf($photo->source_path);
    }

    /**
     * A path on the local file system that the converter may read. The
     * disks are local (config/filesystems.php).
     */
    public function localPath(Photograph $photo): string
    {
        return $this->disk()->path($photo->source_path);
    }

    /**
     * @return resource|null
     */
    public function readStream(Photograph $photo)
    {
        return $this->exists($photo) ? $this->disk()->readStream($photo->source_path) : null;
    }

    /**
     * Every file on the disk, for photos:reconcile.
     *
     * @return list<string>
     */
    public function allPaths(): array
    {
        return array_values($this->disk()->allFiles());
    }

    private function checksumOf(string $path): ?string
    {
        $disk = $this->disk();

        if (! $disk->exists($path)) {
            return null;
        }

        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            return null;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }
}
