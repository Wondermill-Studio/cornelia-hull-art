<?php

namespace App\Photos;

use App\Models\Photograph;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The generated web sizes, on the private `derivatives` disk, as
 * `{photograph id}/{size name}.webp`. Regenerable at will from the source,
 * so they may be replaced, and stray ones deleted, freely: once PhotoDisks
 * has checked that this disk is kept apart from the others.
 */
final class DerivativeStore
{
    public function disk(): Filesystem
    {
        return Storage::disk((string) config('photos.disks.derivatives'));
    }

    /**
     * The size names in configuration.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        /** @var array<string, int> $sizes */
        $sizes = config('photos.sizes', []);

        return array_map(strval(...), array_keys($sizes));
    }

    public function path(Photograph $photo, string $name): string
    {
        return $photo->id.'/'.$name.'.webp';
    }

    /**
     * Puts a generated file in place: written beside it under a temporary
     * name, then renamed over the old one, so a reader never sees half a file.
     */
    public function put(Photograph $photo, string $name, string $localFile): void
    {
        $disk = $this->disk();
        $final = $this->path($photo, $name);
        $partial = $final.'.partial-'.Str::lower(Str::random(8));
        $stream = fopen($localFile, 'rb');

        if ($stream === false) {
            throw new \RuntimeException('A generated size could not be opened.');
        }

        try {
            $disk->writeStream($partial, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        // A rename on the local disk, which replaces the old file in one step.
        $disk->move($partial, $final);
    }

    public function exists(Photograph $photo, string $name): bool
    {
        return $this->disk()->exists($this->path($photo, $name));
    }

    /**
     * Whether every configured size is there.
     */
    public function complete(Photograph $photo): bool
    {
        foreach (self::names() as $name) {
            if (! $this->exists($photo, $name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The folders of photographs on the disk, as photograph ids.
     *
     * @return list<string>
     */
    public function folders(): array
    {
        return array_values($this->disk()->directories());
    }

    public function deleteFolder(string $folder): void
    {
        PhotoDisks::assertSeparate();
        $this->disk()->deleteDirectory($folder);
    }

    /**
     * @return list<string>
     */
    public function filesIn(string $folder): array
    {
        return array_values($this->disk()->files($folder));
    }

    public function deleteFile(string $path): void
    {
        PhotoDisks::assertSeparate();
        $this->disk()->delete($path);
    }
}
