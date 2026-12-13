<?php

namespace App\Photos\Color;

/**
 * Builds small ICC version 2 matrix/TRC display profiles from published
 * colorimetry (primaries, white point, tone curve), so the pipeline has an
 * sRGB profile to convert to without shipping a profile file of unclear
 * licence or relying on one the host may not have.
 *
 * The numbers are the standards' own: sRGB (IEC 61966-2-1) primaries, D65
 * white and its piecewise curve; Display P3 (sRGB's curve and white with
 * DCI-P3 primaries); and the primaries and 563/256 gamma of the Adobe RGB
 * (1998) encoding, which tests use for a wide-gamut sample. Colorants are
 * adapted from D65 to the profile connection space's D50 white with the
 * Bradford transform, as ICC requires.
 *
 * The profiles are what a colour engine (Little CMS, under ImageMagick)
 * needs for a relative colorimetric conversion: header, description,
 * copyright, media white point and the three colorants and curves.
 */
final class IccProfile
{
    private const D65 = [0.3127, 0.3290];

    /** The ICC profile connection space's white, D50, in XYZ. */
    private const D50_XYZ = [0.9642, 1.0, 0.8249];

    private const BRADFORD = [
        [0.8951, 0.2664, -0.1614],
        [-0.7502, 1.7135, 0.0367],
        [0.0389, -0.0685, 1.0296],
    ];

    public static function srgb(): string
    {
        static $profile = null;

        return $profile ??= self::build(
            'sRGB (built by the studio from IEC 61966-2-1)',
            [[0.64, 0.33], [0.30, 0.60], [0.15, 0.06]],
            self::srgbCurve(),
        );
    }

    public static function displayP3(): string
    {
        return self::build(
            'Display P3 (built by the studio)',
            [[0.680, 0.320], [0.265, 0.690], [0.150, 0.060]],
            self::srgbCurve(),
        );
    }

    /** A wide-gamut profile with the primaries and gamma of Adobe RGB (1998). */
    public static function adobeRgbPrimaries(): string
    {
        return self::build(
            'Wide gamut, Adobe RGB (1998) primaries (built by the studio)',
            [[0.64, 0.33], [0.21, 0.71], [0.15, 0.06]],
            ['gamma' => 563 / 256],
        );
    }

    /**
     * The colorants (columns: red, green, blue) as XYZ relative to D50, for
     * the given primaries and a D65 white.
     *
     * @param  array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}, 2: array{0: float, 1: float}}  $primaries
     * @return array{0: array{0: float, 1: float, 2: float}, 1: array{0: float, 1: float, 2: float}, 2: array{0: float, 1: float, 2: float}}
     */
    public static function colorantsD50(array $primaries): array
    {
        $xyz = fn (float $x, float $y): array => [$x / $y, 1.0, (1 - $x - $y) / $y];

        $p = array_map(fn (array $xy) => $xyz($xy[0], $xy[1]), $primaries);
        // Matrix with the primaries as columns.
        $m = [
            [$p[0][0], $p[1][0], $p[2][0]],
            [$p[0][1], $p[1][1], $p[2][1]],
            [$p[0][2], $p[1][2], $p[2][2]],
        ];
        $white = $xyz(self::D65[0], self::D65[1]);
        $s = self::multiplyVector(self::invert($m), $white);
        $rgbToXyz = [];

        for ($row = 0; $row < 3; $row++) {
            for ($column = 0; $column < 3; $column++) {
                $rgbToXyz[$row][$column] = $m[$row][$column] * $s[$column];
            }
        }

        $sourceCone = self::multiplyVector(self::BRADFORD, $white);
        $targetCone = self::multiplyVector(self::BRADFORD, self::D50_XYZ);
        $scale = [
            [$targetCone[0] / $sourceCone[0], 0, 0],
            [0, $targetCone[1] / $sourceCone[1], 0],
            [0, 0, $targetCone[2] / $sourceCone[2]],
        ];
        $adapt = self::multiply(self::invert(self::BRADFORD), self::multiply($scale, self::BRADFORD));
        $adapted = self::multiply($adapt, $rgbToXyz);

        /** @var array{0: array{0: float, 1: float, 2: float}, 1: array{0: float, 1: float, 2: float}, 2: array{0: float, 1: float, 2: float}} $columns */
        $columns = [
            [$adapted[0][0], $adapted[1][0], $adapted[2][0]],
            [$adapted[0][1], $adapted[1][1], $adapted[2][1]],
            [$adapted[0][2], $adapted[1][2], $adapted[2][2]],
        ];

        return $columns;
    }

    /**
     * @param  array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}, 2: array{0: float, 1: float}}  $primaries
     * @param  array{gamma: float}|list<int>  $curve  A gamma, or a table of 16-bit values.
     */
    private static function build(string $description, array $primaries, array $curve): string
    {
        $colorants = self::colorantsD50($primaries);
        $trc = self::curve($curve);

        $tags = [
            'desc' => self::textDescription($description),
            'cprt' => self::text('No copyright: built from published colorimetry.'),
            'wtpt' => self::xyz(self::D50_XYZ),
            'rXYZ' => self::xyz($colorants[0]),
            'gXYZ' => self::xyz($colorants[1]),
            'bXYZ' => self::xyz($colorants[2]),
            'rTRC' => $trc,
            'gTRC' => $trc,
            'bTRC' => $trc,
        ];

        $count = count($tags);
        $offset = 128 + 4 + 12 * $count;
        $table = pack('N', $count);
        $data = '';
        // Identical data is stored once and shared, as profiles usually do.
        $placed = [];

        foreach ($tags as $signature => $bytes) {
            if (! isset($placed[$bytes])) {
                $placed[$bytes] = $offset + strlen($data);
                $data .= $bytes.str_repeat("\0", (4 - strlen($bytes) % 4) % 4);
            }

            $table .= $signature.pack('NN', $placed[$bytes], strlen($bytes));
        }

        $size = 128 + strlen($table) + strlen($data);

        $header = pack('N', $size)
            .'lcms'
            .pack('N', 0x02100000)
            .'mntr'.'RGB '.'XYZ '
            .pack('n6', 2026, 1, 1, 0, 0, 0)
            .'acsp'
            .str_repeat("\0", 4)        // primary platform
            .pack('N', 0)               // flags
            .str_repeat("\0", 8)        // manufacturer, model
            .str_repeat("\0", 8)        // attributes
            .pack('N', 0)               // rendering intent: perceptual
            .self::s15Fixed16(self::D50_XYZ)
            .str_repeat("\0", 4)        // creator
            .str_repeat("\0", 16 + 28); // profile id, reserved

        return $header.$table.$data;
    }

    /**
     * @return list<int>
     */
    private static function srgbCurve(): array
    {
        $table = [];

        for ($i = 0; $i < 1024; $i++) {
            $v = $i / 1023;
            $linear = $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            $table[] = (int) round($linear * 65535);
        }

        return $table;
    }

    /**
     * @param  array{gamma: float}|list<int>  $curve
     */
    private static function curve(array $curve): string
    {
        if (isset($curve['gamma'])) {
            // u8Fixed8Number.
            return 'curv'.pack('N', 0).pack('N', 1).pack('n', (int) round($curve['gamma'] * 256));
        }

        /** @var list<int> $curve */
        return 'curv'.pack('N', 0).pack('N', count($curve)).pack('n*', ...$curve);
    }

    /**
     * @param  array<int, float>  $xyz
     */
    private static function xyz(array $xyz): string
    {
        return 'XYZ '.pack('N', 0).self::s15Fixed16($xyz);
    }

    private static function text(string $text): string
    {
        return 'text'.pack('N', 0).$text."\0";
    }

    private static function textDescription(string $text): string
    {
        return 'desc'.pack('N', 0)
            .pack('N', strlen($text) + 1).$text."\0"
            .pack('NN', 0, 0)           // Unicode language and count
            .pack('nC', 0, 0)           // ScriptCode code and count
            .str_repeat("\0", 67);
    }

    /**
     * @param  array<int, float>  $values
     */
    private static function s15Fixed16(array $values): string
    {
        $bytes = '';

        foreach ($values as $value) {
            $fixed = (int) round($value * 65536);
            $bytes .= pack('N', $fixed < 0 ? $fixed + 0x100000000 : $fixed);
        }

        return $bytes;
    }

    /**
     * @param  array<int, array<int, float|int>>  $a
     * @param  array<int, array<int, float|int>>  $b
     * @return array<int, array<int, float>>
     */
    private static function multiply(array $a, array $b): array
    {
        $result = [];

        for ($i = 0; $i < 3; $i++) {
            for ($j = 0; $j < 3; $j++) {
                $result[$i][$j] = $a[$i][0] * $b[0][$j] + $a[$i][1] * $b[1][$j] + $a[$i][2] * $b[2][$j];
            }
        }

        return $result;
    }

    /**
     * @param  array<int, array<int, float|int>>  $m
     * @param  array<int, float>  $v
     * @return array<int, float>
     */
    private static function multiplyVector(array $m, array $v): array
    {
        return [
            $m[0][0] * $v[0] + $m[0][1] * $v[1] + $m[0][2] * $v[2],
            $m[1][0] * $v[0] + $m[1][1] * $v[1] + $m[1][2] * $v[2],
            $m[2][0] * $v[0] + $m[2][1] * $v[1] + $m[2][2] * $v[2],
        ];
    }

    /**
     * @param  array<int, array<int, float|int>>  $m
     * @return array<int, array<int, float>>
     */
    private static function invert(array $m): array
    {
        [[$a, $b, $c], [$d, $e, $f], [$g, $h, $i]] = $m;
        $det = $a * ($e * $i - $f * $h) - $b * ($d * $i - $f * $g) + $c * ($d * $h - $e * $g);

        return [
            [($e * $i - $f * $h) / $det, ($c * $h - $b * $i) / $det, ($b * $f - $c * $e) / $det],
            [($f * $g - $d * $i) / $det, ($a * $i - $c * $g) / $det, ($c * $d - $a * $f) / $det],
            [($d * $h - $e * $g) / $det, ($b * $g - $a * $h) / $det, ($a * $e - $b * $d) / $det],
        ];
    }
}
