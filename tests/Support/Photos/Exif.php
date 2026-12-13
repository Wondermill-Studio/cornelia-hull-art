<?php

namespace Tests\Support\Photos;

/**
 * Builds a JPEG APP1 EXIF segment (little-endian TIFF) holding the fields a
 * camera writes: make, model, software, artist, copyright, orientation; in
 * the EXIF sub-directory the camera owner, body serial number and lens; and
 * a GPS sub-directory with latitude and longitude. For test samples only.
 */
final class Exif
{
    private const BYTE = 1;

    private const ASCII = 2;

    private const SHORT = 3;

    private const LONG = 4;

    private const RATIONAL = 5;

    /**
     * @param  array{make?: string, model?: string, software?: string, artist?: string, copyright?: string, orientation?: int, serial?: string, owner?: string, lens?: string, gps?: array{0: array{int,int}, 1: array{int,int}, 2: array{int,int}, 3: string, 4: array{int,int}, 5: array{int,int}, 6: array{int,int}, 7: string}}  $fields
     */
    public static function block(array $fields): string
    {
        $ifd0 = [];
        $exif = [];
        $gps = [];

        foreach (['make' => 0x010F, 'model' => 0x0110, 'software' => 0x0131, 'artist' => 0x013B, 'copyright' => 0x8298] as $key => $tag) {
            if (isset($fields[$key])) {
                $ifd0[$tag] = [self::ASCII, $fields[$key]];
            }
        }

        if (isset($fields['orientation'])) {
            $ifd0[0x0112] = [self::SHORT, $fields['orientation']];
        }

        foreach (['owner' => 0xA430, 'serial' => 0xA431, 'lens' => 0xA434] as $key => $tag) {
            if (isset($fields[$key])) {
                $exif[$tag] = [self::ASCII, $fields[$key]];
            }
        }

        if (isset($fields['gps'])) {
            [$latD, $latM, $latS, $latRef, $lonD, $lonM, $lonS, $lonRef] = $fields['gps'];
            $gps[0x0000] = [self::BYTE, "\x02\x02\x00\x00"];
            $gps[0x0001] = [self::ASCII, $latRef];
            $gps[0x0002] = [self::RATIONAL, [$latD, $latM, $latS]];
            $gps[0x0003] = [self::ASCII, $lonRef];
            $gps[0x0004] = [self::RATIONAL, [$lonD, $lonM, $lonS]];
        }

        // Layout: header (8), IFD0, then the sub-directories, each followed
        // by its own out-of-line values.
        $ifd0Count = count($ifd0) + ($exif !== [] ? 1 : 0) + ($gps !== [] ? 1 : 0);
        $offset = 8;
        $ifd0Size = self::ifdSize($ifd0Count, $ifd0);
        $exifOffset = $offset + $ifd0Size;
        $exifSize = $exif !== [] ? self::ifdSize(count($exif), $exif) : 0;
        $gpsOffset = $exifOffset + $exifSize;

        if ($exif !== []) {
            $ifd0[0x8769] = [self::LONG, $exifOffset];
        }

        if ($gps !== []) {
            $ifd0[0x8825] = [self::LONG, $gpsOffset];
        }

        $tiff = "II*\x00".pack('V', 8)
            .self::ifd($ifd0, $offset)
            .($exif !== [] ? self::ifd($exif, $exifOffset) : '')
            .($gps !== [] ? self::ifd($gps, $gpsOffset) : '');

        $payload = "Exif\x00\x00".$tiff;

        return "\xFF\xE1".pack('n', 2 + strlen($payload)).$payload;
    }

    /**
     * @param  array<int, array{0: int, 1: mixed}>  $entries
     */
    private static function ifdSize(int $count, array $entries): int
    {
        $size = 2 + 12 * $count + 4;

        foreach ($entries as [$type, $value]) {
            $data = self::data($type, $value);
            $size += strlen($data) > 4 ? strlen($data) + (strlen($data) % 2) : 0;
        }

        return $size;
    }

    /**
     * @param  array<int, array{0: int, 1: mixed}>  $entries
     */
    private static function ifd(array $entries, int $offset): string
    {
        ksort($entries);
        $count = count($entries);
        $dataOffset = $offset + 2 + 12 * $count + 4;
        $table = pack('v', $count);
        $extra = '';

        foreach ($entries as $tag => $entry) {
            [$type, $value] = $entry;
            $data = self::data($type, $value);
            $units = match ($type) {
                self::BYTE, self::ASCII => strlen($data),
                self::SHORT => 1,
                self::LONG => strlen($data) / 4,
                self::RATIONAL => strlen($data) / 8,
                default => 1,
            };

            if (strlen($data) <= 4) {
                $table .= pack('vvV', $tag, $type, $units).str_pad($data, 4, "\0");
            } else {
                $table .= pack('vvVV', $tag, $type, $units, $dataOffset + strlen($extra));
                $extra .= $data.(strlen($data) % 2 ? "\0" : '');
            }
        }

        return $table.pack('V', 0).$extra;
    }

    private static function data(int $type, mixed $value): string
    {
        return match ($type) {
            self::BYTE => (string) $value,
            self::ASCII => ((string) $value)."\0",
            self::SHORT => pack('v', (int) $value),
            self::LONG => pack('V', (int) $value),
            self::RATIONAL => implode('', array_map(fn (array $pair) => pack('VV', $pair[0], $pair[1]), (array) $value)),
            default => '',
        };
    }
}
