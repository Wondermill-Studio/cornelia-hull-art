<?php

namespace App\Photos\Upload;

/**
 * Whether a JPEG file runs to its end-of-image marker. A copy that was cut
 * short decodes without an error (the decoder fills the rest with grey and
 * only warns), so the upload checks the file's structure as well: the
 * segments up to the first scan, then the compressed data to the end marker.
 * Anything after the end marker is ignored, as decoders do.
 */
final class JpegStructure
{
    public static function isComplete(string $path): bool
    {
        $data = @file_get_contents($path);

        if (! is_string($data) || ! str_starts_with($data, "\xFF\xD8")) {
            return false;
        }

        $length = strlen($data);
        $position = 2;
        $inScan = false;

        while ($position < $length) {
            if (! $inScan) {
                // Between segments: expect a marker.
                if ($data[$position] !== "\xFF") {
                    return false;
                }

                while ($position < $length && $data[$position] === "\xFF") {
                    $position++;
                }

                if ($position >= $length) {
                    return false;
                }

                $marker = ord($data[$position]);
                $position++;

                if ($marker === 0xD9) {
                    return true;
                }

                if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                    continue;
                }

                if ($position + 2 > $length) {
                    return false;
                }

                $segment = unpack('n', substr($data, $position, 2))[1] ?? 0;

                if ($segment < 2) {
                    return false;
                }

                $position += $segment;
                $inScan = $marker === 0xDA;

                continue;
            }

            // Compressed data: find the next marker that is not stuffing or a restart.
            $next = strpos($data, "\xFF", $position);

            if ($next === false || $next + 1 >= $length) {
                return false;
            }

            $byte = ord($data[$next + 1]);

            if ($byte === 0x00 || $byte === 0xFF || ($byte >= 0xD0 && $byte <= 0xD7)) {
                $position = $next + ($byte === 0xFF ? 1 : 2);

                continue;
            }

            $position = $next;
            $inScan = false;
        }

        return false;
    }
}
