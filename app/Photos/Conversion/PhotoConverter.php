<?php

namespace App\Photos\Conversion;

use App\Photos\Upload\FileSniffer;
use Imagick;
use ImagickException;
use Throwable;

/**
 * Turns one source photograph into the web sizes (plan section 6,
 * "Derivatives"; D-075). Pure image work on local files: it knows nothing
 * of queues, disks, the database or when it runs, so the same conversion
 * can be run by a queued job, a command, or something else on another host.
 *
 * For every size:
 * - fitted inside the bound, keeping the shape: never cropped, never
 *   distorted, never enlarged (a source smaller than a bound keeps its own
 *   size, and the result records the true size);
 * - turned the right way up by the orientation flag, which is then dropped
 *   (an invalid flag counts as "normal");
 * - converted to sRGB from an embedded colour profile; a photograph without
 *   one is taken to be sRGB already;
 * - stripped of every metadata block (EXIF with location, camera, serial
 *   number and software; XMP; IPTC; comments; the colour profile);
 * - written as WebP.
 *
 * The source file is only read. ImageMagick's resource limits come from
 * the options; the coder is named explicitly from the type decided by the
 * file's leading bytes, so ImageMagick never guesses a format from content.
 *
 * Not final only so that a test can watch what it is asked to do.
 */
class PhotoConverter
{
    private const CODERS = [
        FileSniffer::JPEG => 'JPEG',
        FileSniffer::PNG => 'PNG',
        FileSniffer::WEBP => 'WEBP',
    ];

    public function __construct(private readonly ConversionOptions $options) {}

    /**
     * Makes every size of the source into $directory as {name}.webp.
     *
     * @throws ConversionFailed
     */
    public function convert(string $sourcePath, string $kind, string $directory): ConversionResult
    {
        if (! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw new ConversionFailed('missing');
        }

        $this->applyLimits();
        $image = null;
        $current = null;

        try {
            $image = $this->read($sourcePath, $kind, $this->options->largestBound());
            $sideways = $this->orient($image);
            $this->toSrgb($image);
            $image->stripImage();
            $image->setImageDepth(8);

            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            $sizes = $this->options->sizes;
            arsort($sizes);
            $made = [];
            $current = $image;

            // Largest first, each made from the one before: cheaper than
            // resizing the source every time, and still only ever shrinking.
            foreach ($sizes as $name => $bound) {
                $current = $this->fitted($current, $bound, $current === $image);
                $path = rtrim($directory, '/').'/'.$name.'.webp';
                $made[$name] = $this->writeWebp($current, $path);
            }

            // The caller's order, not largest first.
            $ordered = [];

            foreach (array_keys($this->options->sizes) as $name) {
                $ordered[$name] = $made[$name];
            }

            // The source's own size, oriented: the decoded image may have
            // been shrunk on load, so it comes from the header.
            [$sourceWidth, $sourceHeight] = $this->orientedSourceSize($sourcePath, $sideways, $width, $height);

            return new ConversionResult($sourceWidth, $sourceHeight, $ordered);
        } catch (ConversionFailed $failed) {
            throw $failed;
        } catch (Throwable $exception) {
            throw new ConversionFailed($this->reasonFor($exception), $exception);
        } finally {
            if ($current !== null && $current !== $image) {
                $current->clear();
            }

            $image?->clear();
        }
    }

    /**
     * Checks that the source decodes, as cheaply as possible: a JPEG is
     * decoded whole but at an eighth of its size (the compressed data is
     * still read to its end); a PNG or WebP is decoded whole.
     *
     * @throws ConversionFailed
     */
    public function assertDecodes(string $sourcePath, string $kind): void
    {
        $this->applyLimits();
        $image = null;

        try {
            $image = $this->read($sourcePath, $kind, 1);

            if ($image->getImageWidth() < 1 || $image->getImageHeight() < 1) {
                throw new ConversionFailed('unreadable');
            }
        } catch (ConversionFailed $failed) {
            throw $failed;
        } catch (Throwable $exception) {
            throw new ConversionFailed($this->reasonFor($exception), $exception);
        } finally {
            $image?->clear();
        }
    }

    private function applyLimits(): void
    {
        $limits = [
            Imagick::RESOURCETYPE_AREA => $this->options->areaPixels,
            Imagick::RESOURCETYPE_MEMORY => $this->options->memoryBytes,
            Imagick::RESOURCETYPE_MAP => $this->options->mapBytes,
            Imagick::RESOURCETYPE_DISK => $this->options->diskBytes,
            Imagick::RESOURCETYPE_THREAD => $this->options->threads,
        ];

        if (defined(Imagick::class.'::RESOURCETYPE_TIME')) {
            $limits[Imagick::RESOURCETYPE_TIME] = $this->options->timeSeconds;
        }

        // Older builds of the extension lack these two; the host's policy
        // then still bounds them.
        foreach (['RESOURCETYPE_WIDTH' => $this->options->widthPixels, 'RESOURCETYPE_HEIGHT' => $this->options->heightPixels] as $name => $value) {
            if (defined(Imagick::class.'::'.$name)) {
                $limits[(int) constant(Imagick::class.'::'.$name)] = $value;
            }
        }

        foreach ($limits as $type => $value) {
            if ($value > 0) {
                Imagick::setResourceLimit($type, $value);
            }
        }
    }

    /**
     * Reads the first frame with the named coder. A JPEG is shrunk while it
     * is decoded (by a power of two, never below $bound on its longest
     * side), which keeps a 60-megapixel photograph's memory in hand.
     */
    private function read(string $path, string $kind, int $bound): Imagick
    {
        $coder = self::CODERS[$kind] ?? throw new ConversionFailed('unreadable');
        $size = @getimagesize($path);

        // Beyond the configured width or height ImageMagick refuses to read
        // it, saying only that it failed: say why, before it tries.
        if (is_array($size) && (($this->options->widthPixels > 0 && $size[0] > $this->options->widthPixels)
            || ($this->options->heightPixels > 0 && $size[1] > $this->options->heightPixels))) {
            throw new ConversionFailed('too_big');
        }

        $image = new Imagick;

        if ($kind === FileSniffer::JPEG && $bound > 0) {
            if (is_array($size) && $size[0] > 0 && $size[1] > 0) {
                $factor = 1;

                while ($factor < 8 && max($size[0], $size[1]) / ($factor * 2) >= $bound) {
                    $factor *= 2;
                }

                if ($factor > 1) {
                    $image->setOption('jpeg:size', intdiv($size[0], $factor).'x'.intdiv($size[1], $factor));
                }
            }
        }

        $image->readImage($coder.':'.$path.'[0]');

        if ($image->getNumberImages() > 1) {
            $image->setIteratorIndex(0);
        }

        return $image;
    }

    /**
     * Applies the orientation flag to the pixels and drops it. Returns
     * whether the image was turned on its side (flags 5 to 8).
     */
    private function orient(Imagick $image): bool
    {
        $orientation = $image->getImageOrientation();
        $valid = in_array($orientation, [2, 3, 4, 5, 6, 7, 8], true);

        if ($valid) {
            $image->autoOrient();
        }

        $image->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);

        return $valid && $orientation >= Imagick::ORIENTATION_LEFTTOP;
    }

    private function toSrgb(Imagick $image): void
    {
        $profiles = $image->getImageProfiles('icc', false);

        if ($profiles !== []) {
            try {
                $image->profileImage('icc', $this->options->srgbProfile);

                return;
            } catch (ImagickException) {
                // A damaged profile: drop it and carry on as if untagged.
                $image->profileImage('icc', null);
            }
        }

        if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
            $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        }
    }

    private function fitted(Imagick $image, int $bound, bool $copy): Imagick
    {
        $width = $image->getImageWidth();
        $height = $image->getImageHeight();
        $result = $copy ? clone $image : $image;

        if (max($width, $height) <= $bound) {
            return $result;
        }

        if ($width >= $height) {
            $newWidth = $bound;
            $newHeight = max(1, (int) round($height * $bound / $width));
        } else {
            $newHeight = $bound;
            $newWidth = max(1, (int) round($width * $bound / $height));
        }

        $result->resizeImage($newWidth, $newHeight, Imagick::FILTER_LANCZOS, 1);

        return $result;
    }

    /**
     * @return array{path: string, width: int, height: int, bytes: int}
     */
    private function writeWebp(Imagick $image, string $path): array
    {
        $webp = clone $image;

        try {
            $webp->setImageFormat('WEBP');
            $webp->setImageCompressionQuality($this->options->quality);
            $webp->setOption('webp:method', '4');
            $webp->stripImage();
            $blob = $webp->getImageBlob();

            if (file_put_contents($path, $blob) !== strlen($blob)) {
                throw new ConversionFailed('other');
            }

            return [
                'path' => $path,
                'width' => $webp->getImageWidth(),
                'height' => $webp->getImageHeight(),
                'bytes' => strlen($blob),
            ];
        } finally {
            $webp->clear();
        }
    }

    /**
     * The source's own pixel size once oriented: from its header, with
     * width and height swapped when the image was turned on its side.
     *
     * @return array{0: int, 1: int}
     */
    private function orientedSourceSize(string $path, bool $sideways, int $decodedWidth, int $decodedHeight): array
    {
        $size = @getimagesize($path);

        if (! is_array($size) || $size[0] < 1 || $size[1] < 1) {
            return [$decodedWidth, $decodedHeight];
        }

        return $sideways ? [$size[1], $size[0]] : [$size[0], $size[1]];
    }

    private function reasonFor(Throwable $exception): string
    {
        $message = strtolower($exception->getMessage());

        foreach (['cache resources exhausted', 'memory allocation failed', 'time limit exceeded', 'exceeds limit', 'too large', 'resource'] as $tooBig) {
            if (str_contains($message, $tooBig)) {
                return 'too_big';
            }
        }

        if ($exception instanceof ImagickException) {
            return 'unreadable';
        }

        return 'other';
    }
}
