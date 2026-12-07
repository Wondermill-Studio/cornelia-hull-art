<?php

namespace App\Catalog\Archive;

use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\Upload\FileSniffer;
use App\Photos\Upload\ImageHeader;
use App\Photos\Upload\JpegStructure;

/**
 * Checks a file from the archive the way an upload is checked
 * (App\Actions\Photos\ReceivePhoto), with the same limits from
 * config/photos.php, before it is given to the site's source store:
 *
 * 1. it is there, and no larger than the upload limit;
 * 2. its SHA-256 is the one the ledger records, when the ledger has one;
 * 3. its kind, from its leading bytes, is one the site accepts;
 * 4. its pixel size and longest side, from its header, are within limits;
 * 5. it decodes.
 *
 * The file is only read. Nothing is written anywhere by this class.
 */
final class PhotoFileCheck
{
    public function __construct(private readonly PhotoConverter $converter) {}

    /**
     * @param  string  $expectedSha256  The ledger's checksum, or '' when it has none.
     *
     * @throws PhotoFileRefused
     */
    public function inspect(?string $path, string $expectedSha256 = ''): CheckedPhotoFile
    {
        if ($path === null || ! is_file($path) || ! is_readable($path)) {
            throw new PhotoFileRefused('missing');
        }

        $bytes = (int) filesize($path);

        if ($bytes > (int) config('photos.upload.max_bytes')) {
            throw new PhotoFileRefused('too_large');
        }

        $sha256 = (string) hash_file('sha256', $path);

        if ($expectedSha256 !== '' && ! hash_equals(strtolower($expectedSha256), $sha256)) {
            throw new PhotoFileRefused('checksum_mismatch');
        }

        $head = (string) @file_get_contents($path, false, null, 0, FileSniffer::HEAD_BYTES);
        $sniffed = FileSniffer::sniff($head, basename($path));

        if (! $sniffed->isAccepted() || ! in_array($sniffed->kind, (array) config('photos.upload.accepted'), true)) {
            throw new PhotoFileRefused('wrong_kind');
        }

        /** @var string $kind */
        $kind = $sniffed->kind;
        $header = ImageHeader::read($path, $kind) ?? throw new PhotoFileRefused('unreadable');

        if ($header->pixels() > (int) config('photos.upload.max_pixels')) {
            throw new PhotoFileRefused('too_many_pixels');
        }

        if ($header->longestSide() > (int) config('photos.upload.max_side')) {
            throw new PhotoFileRefused('too_long');
        }

        if ($kind === FileSniffer::JPEG && ! JpegStructure::isComplete($path)) {
            throw new PhotoFileRefused('unreadable');
        }

        try {
            $this->converter->assertDecodes($path, $kind);
        } catch (ConversionFailed $failed) {
            throw new PhotoFileRefused($failed->reason === 'too_big' ? 'too_many_pixels' : 'unreadable');
        }

        return new CheckedPhotoFile(
            path: $path,
            kind: $kind,
            mimeType: (string) $sniffed->mimeType,
            extension: $kind === FileSniffer::JPEG ? 'jpg' : $kind,
            bytes: $bytes,
            sha256: $sha256,
            width: $header->width(),
            height: $header->height(),
        );
    }
}
