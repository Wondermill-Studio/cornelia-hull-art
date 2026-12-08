<?php

namespace App\Photos\Upload;

/**
 * Decides what a file is from its leading bytes, never from its name or the
 * type the browser claims (plan section 6, "Uploads"). Returns an accepted
 * kind (jpeg, png, webp) or the kind of refusal, which chooses the helpful
 * message in lang/en/photos.php.
 *
 * The name is consulted for one thing only: telling a camera's RAW file
 * from a plain TIFF, which begin with the same bytes, so that the refusal
 * gives the right advice. It never makes a file acceptable.
 */
final class FileSniffer
{
    /** How many leading bytes are read. */
    public const HEAD_BYTES = 4096;

    public const JPEG = 'jpeg';

    public const PNG = 'png';

    public const WEBP = 'webp';

    /** Extensions of camera RAW formats that are TIFF underneath. */
    private const RAW_EXTENSIONS = ['dng', 'nef', 'nrw', 'arw', 'srf', 'sr2', 'cr2', 'raf', 'orf', 'rw2', 'pef', 'srw', 'erf', 'kdc', 'dcr', 'mos', 'mrw', 'x3f', '3fr', 'iiq', 'rwl'];

    /** ISO media brands of HEIC/HEIF photographs. */
    private const HEIC_BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1', 'mif2'];

    private const AVIF_BRANDS = ['avif', 'avis'];

    public static function sniff(string $head, string $originalName = ''): SniffResult
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($head === '') {
            return SniffResult::refused('empty');
        }

        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return SniffResult::accepted(self::JPEG, 'image/jpeg');
        }

        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            return SniffResult::accepted(self::PNG, 'image/png');
        }

        if (strlen($head) >= 12 && str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return SniffResult::accepted(self::WEBP, 'image/webp');
        }

        if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp') {
            return SniffResult::refused(self::isoMediaKind($head));
        }

        if (str_starts_with($head, 'FUJIFILMCCD-RAW')
            || str_starts_with($head, "IIRO\x08\x00") || str_starts_with($head, "IIRS\x08\x00")
            || str_starts_with($head, "IIU\x00") || str_starts_with($head, "\x00MRM")
            || str_starts_with($head, 'FOVb')) {
            return SniffResult::refused('raw');
        }

        if (str_starts_with($head, "II*\x00") || str_starts_with($head, "MM\x00*")
            || str_starts_with($head, "II+\x00") || str_starts_with($head, "MM\x00+")) {
            return SniffResult::refused(
                substr($head, 8, 2) === 'CR' || in_array($extension, self::RAW_EXTENSIONS, true) ? 'raw' : 'tiff'
            );
        }

        if (str_starts_with($head, '8BPS')) {
            return SniffResult::refused('psd');
        }

        if (str_starts_with($head, '%PDF-')) {
            return SniffResult::refused('pdf');
        }

        if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
            return SniffResult::refused('gif');
        }

        if (str_starts_with($head, 'BM') && strlen($head) >= 14) {
            return SniffResult::refused('bmp');
        }

        if (str_starts_with($head, "\x1A\x45\xDF\xA3")
            || (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'AVI ')
            || str_starts_with($head, "\x00\x00\x01\xBA") || str_starts_with($head, "\x00\x00\x01\xB3")) {
            return SniffResult::refused('video');
        }

        if (self::looksLikeSvg($head)) {
            return SniffResult::refused('svg');
        }

        return SniffResult::refused('unknown');
    }

    private static function isoMediaKind(string $head): string
    {
        // The major brand, then the compatible brands that follow.
        $size = unpack('N', substr($head, 0, 4))[1] ?? 0;
        $size = max(16, min((int) $size, strlen($head)));
        $brands = [substr($head, 8, 4)];

        for ($offset = 16; $offset + 4 <= $size; $offset += 4) {
            $brands[] = substr($head, $offset, 4);
        }

        $brands = array_map(fn (string $brand) => strtolower(trim($brand)), $brands);

        if (array_intersect($brands, self::AVIF_BRANDS) !== []) {
            return 'avif';
        }

        if (array_intersect($brands, self::HEIC_BRANDS) !== []) {
            return 'heic';
        }

        if (in_array('crx', $brands, true)) {
            return 'raw';
        }

        return 'video';
    }

    private static function looksLikeSvg(string $head): bool
    {
        $text = ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head);

        if (! str_starts_with($text, '<')) {
            return false;
        }

        return stripos($text, '<svg') !== false || str_starts_with($text, '<?xml');
    }
}
