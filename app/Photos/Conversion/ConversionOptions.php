<?php

namespace App\Photos\Conversion;

use App\Photos\Color\IccProfile;

/**
 * Everything one conversion needs to know, given to PhotoConverter rather
 * than read by it, so the conversion knows nothing of where it runs.
 */
final readonly class ConversionOptions
{
    /**
     * @param  array<string, int>  $sizes  name => longest side in pixels
     */
    public function __construct(
        public array $sizes,
        public int $quality,
        public int $memoryBytes,
        public int $mapBytes,
        public int $diskBytes,
        public int $timeSeconds,
        public int $threads,
        public string $srgbProfile,
        public int $areaPixels = 0,
        public int $widthPixels = 0,
        public int $heightPixels = 0,
    ) {}

    public static function fromConfig(): self
    {
        /** @var array<string, int|string> $sizes */
        $sizes = config('photos.sizes', []);

        return new self(
            sizes: array_map(intval(...), $sizes),
            quality: max(1, min(100, (int) config('photos.webp_quality', 82))),
            memoryBytes: (int) config('photos.conversion.memory_bytes'),
            mapBytes: (int) config('photos.conversion.map_bytes'),
            diskBytes: (int) config('photos.conversion.disk_bytes'),
            timeSeconds: (int) config('photos.conversion.time_seconds'),
            threads: max(1, (int) config('photos.conversion.threads', 1)),
            srgbProfile: IccProfile::srgb(),
            areaPixels: (int) config('photos.conversion.area_pixels'),
            widthPixels: (int) config('photos.conversion.width_pixels'),
            heightPixels: (int) config('photos.conversion.height_pixels'),
        );
    }

    /** The largest bound of all sizes. */
    public function largestBound(): int
    {
        return $this->sizes === [] ? 0 : max($this->sizes);
    }
}
