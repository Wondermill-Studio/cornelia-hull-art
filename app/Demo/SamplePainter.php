<?php

namespace App\Demo;

use Imagick;
use ImagickDraw;
use ImagickPixel;
use RuntimeException;

/**
 * Paints the sample photographs for `demo:artwork`: plain shapes on a
 * coloured ground, made in code. Never real artwork (the repository is
 * public). The same reference always gives the same picture.
 */
final class SamplePainter
{
    /**
     * Grounds and paints, as hex colours. Data for generated files, not a
     * theme: nothing here reaches a stylesheet.
     *
     * @var list<array{ground: string, paints: list<string>}>
     */
    private const PALETTES = [
        ['ground' => '#d9d2c3', 'paints' => ['#4f6d5e', '#a3593a', '#e7c76a', '#2d3a4a']],
        ['ground' => '#203040', 'paints' => ['#d8b45a', '#8fa9c4', '#c96f5a', '#eef0f6']],
        ['ground' => '#eef1f4', 'paints' => ['#9b2c3a', '#3c5a72', '#8a8f79', '#2b2b2b']],
        ['ground' => '#c9d6cf', 'paints' => ['#2f5d5a', '#7a4b2a', '#f3efe2', '#56708c']],
        ['ground' => '#f1e6d6', 'paints' => ['#5a7d3a', '#b5482f', '#355070', '#e0a458']],
    ];

    /**
     * Writes a picture of the given size to a new temporary file and
     * returns its path. The caller deletes it.
     *
     * @param  'jpeg'|'png'  $format
     */
    public function paint(string $reference, int $width, int $height, string $format): string
    {
        // ImageMagick's time limit (set by PhotoConverter for each
        // conversion) counts from when it was last set, for the whole
        // process: setting it again here, to the same value, starts the
        // count afresh, as PhotoConverter does. Without this, painting in a
        // process that converted a photograph over a minute ago (the test
        // suite, a long run of samples) ends the process.
        $seconds = (int) config('photos.conversion.time_seconds');

        if ($seconds > 0 && defined(Imagick::class.'::RESOURCETYPE_TIME')) {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, $seconds);
        }

        mt_srand(crc32($reference));
        $palette = self::PALETTES[mt_rand(0, count(self::PALETTES) - 1)];

        $image = new Imagick;
        $image->newImage($width, $height, new ImagickPixel($palette['ground']));

        $draw = new ImagickDraw;
        $short = min($width, $height);

        // A soft band, a large "stone" and a few smaller shapes.
        $draw->setFillColor(new ImagickPixel($palette['paints'][2]));
        $draw->setFillOpacity(0.55);
        $draw->rectangle(0, (int) ($height * 0.62), $width, $height);

        $draw->setFillOpacity(1);
        $draw->setFillColor(new ImagickPixel($palette['paints'][0]));
        $draw->ellipse($width / 2, $height / 2, $width * 0.36, $height * 0.3, 0, 360);

        for ($i = 0; $i < 5; $i++) {
            $draw->setFillColor(new ImagickPixel($palette['paints'][mt_rand(1, 3)]));
            $radius = max(2, (int) ($short * mt_rand(4, 14) / 100));
            $x = mt_rand($radius, max($radius, $width - $radius));
            $y = mt_rand($radius, max($radius, $height - $radius));

            if ($i % 2 === 0) {
                $draw->circle($x, $y, $x + $radius, $y);
            } else {
                $draw->polygon([
                    ['x' => $x, 'y' => $y - $radius],
                    ['x' => $x + $radius, 'y' => $y + $radius],
                    ['x' => $x - $radius, 'y' => $y + $radius],
                ]);
            }
        }

        // A frame along the edges: a picture cut short would lose it.
        $draw->setFillOpacity(0);
        $draw->setStrokeColor(new ImagickPixel($palette['paints'][3]));
        $draw->setStrokeWidth(max(2, (int) ($short / 60)));
        $draw->rectangle(1, 1, $width - 2, $height - 2);

        $image->drawImage($draw);
        $image->setImageFormat($format);

        if ($format === 'jpeg') {
            $image->setImageCompressionQuality(88);
        }

        $path = tempnam(sys_get_temp_dir(), 'sample-photo-');

        if ($path === false || ! $image->writeImage($format.':'.$path)) {
            throw new RuntimeException('A sample photograph could not be written.');
        }

        $image->clear();
        // Back to unpredictable numbers for anything else in this process.
        mt_srand();

        return $path;
    }
}
