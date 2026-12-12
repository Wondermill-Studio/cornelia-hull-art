<?php

namespace App\Photos\Thumbnails;

/**
 * The part of a photograph an authored thumbnail shows: a rectangle in
 * fractions (0 to 1) of the photograph the right way up, origin top left.
 * Fractions, so the same crop is right for the source, for any generated
 * size of it and for the editor at any size on screen.
 *
 * Kept to six decimal places, which is finer than a pixel of the largest
 * photograph accepted, so that what the editor sends, what is stored and
 * what was rendered compare equal.
 */
final readonly class ThumbnailCrop
{
    public const PLACES = 6;

    /** The smallest side, as a fraction: a crop is never a sliver. */
    public const MIN = 0.02;

    public function __construct(
        public float $x,
        public float $y,
        public float $width,
        public float $height,
    ) {}

    /**
     * A crop inside the photograph, from numbers that may be a little out
     * (rounding in the editor): the size is kept within MIN and 1, then
     * the corner is moved so that the rectangle lies inside.
     */
    public static function fit(float $x, float $y, float $width, float $height): self
    {
        $width = min(1.0, max(self::MIN, $width));
        $height = min(1.0, max(self::MIN, $height));

        return new self(
            round(min(max(0.0, $x), 1.0 - $width), self::PLACES),
            round(min(max(0.0, $y), 1.0 - $height), self::PLACES),
            round($width, self::PLACES),
            round($height, self::PLACES),
        );
    }

    /**
     * @param  array<array-key, mixed>  $values  `x`, `y`, `width`, `height`
     */
    public static function fromArray(array $values): self
    {
        $number = fn (string $key): float => is_numeric($values[$key] ?? null) ? (float) $values[$key] : 0.0;

        return self::fit($number('x'), $number('y'), $number('width'), $number('height'));
    }

    /**
     * @return array{x: float, y: float, width: float, height: float}
     */
    public function toArray(): array
    {
        return ['x' => $this->x, 'y' => $this->y, 'width' => $this->width, 'height' => $this->height];
    }

    /**
     * The rectangle in whole pixels of an image of the given size: at
     * least one pixel each way, and inside the image.
     *
     * @return array{x: int, y: int, width: int, height: int}
     */
    public function pixels(int $imageWidth, int $imageHeight): array
    {
        $width = max(1, min($imageWidth, (int) round($this->width * $imageWidth)));
        $height = max(1, min($imageHeight, (int) round($this->height * $imageHeight)));

        return [
            'x' => max(0, min($imageWidth - $width, (int) round($this->x * $imageWidth))),
            'y' => max(0, min($imageHeight - $height, (int) round($this->y * $imageHeight))),
            'width' => $width,
            'height' => $height,
        ];
    }
}
