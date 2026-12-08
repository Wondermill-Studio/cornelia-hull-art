<?php

namespace App\Actions\Photos;

use App\Enums\ActivityAction;
use App\Enums\PhotoState;
use App\Jobs\GeneratePhotoSizes;
use App\Models\Photograph;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\SourceStore;
use App\Photos\Upload\FileSniffer;
use App\Photos\Upload\ImageHeader;
use App\Photos\Upload\JpegStructure;
use App\Photos\Upload\TicketClaims;
use App\Photos\Upload\UploadRefused;
use App\Support\ActivityRecorder;
use App\Support\PersonName;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

/**
 * Takes one uploaded photograph for a piece or page (plan section 6,
 * "Uploads"). In the request only what must be: check the file, keep it,
 * record it. The sizes are made on the queue.
 *
 * 1. Its kind from its leading bytes: JPEG, PNG or WebP; anything else is
 *    refused with advice (HEIC, RAW, TIFF, PSD, PDF, SVG, video…).
 * 2. Its byte size, then its pixel size and longest side from the header,
 *    before anything decodes it.
 * 3. That it decodes: a JPEG at an eighth of its size and to its end marker;
 *    a PNG or WebP whole, up to photos.upload.decode_check_max_pixels.
 * 4. Its SHA-256; stored on the originals disk byte for byte, read back and
 *    compared; recorded with its name, size and checksum.
 * 5. Added at the end of the piece's photographs: staged if the piece is on
 *    the site (private until her Save, D-082), otherwise live.
 *
 * Idempotent on the upload id: sending the same upload again (the answer
 * was lost) finds the photograph made the first time and answers with it,
 * if it is the same file for the same piece; anything else under that id is
 * refused. Storing and recording run under a lock on the upload id, so two
 * sendings of one upload at once store one source, not two.
 * The same file already on this piece is reported, not refused, so the
 * studio can ask her whether to keep both.
 */
final class ReceivePhoto
{
    public function __construct(
        private readonly SourceStore $sources,
        private readonly PhotoConverter $converter,
    ) {}

    /**
     * @throws UploadRefused
     */
    public function __invoke(TicketClaims $claims, ?UploadedFile $file): ReceivedPhoto
    {
        if ($file === null || ! $file->isValid()) {
            $tooLarge = in_array($file?->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);

            throw new UploadRefused($tooLarge ? 'too_large_unknown' : 'not_sent', 422, $this->sizeWords(0));
        }

        $path = $file->getRealPath();

        if ($path === false) {
            throw new UploadRefused('not_sent');
        }

        $bytes = (int) $file->getSize();
        $maxBytes = (int) config('photos.upload.max_bytes');

        if ($bytes > $maxBytes) {
            throw new UploadRefused('too_large', 422, $this->sizeWords($bytes));
        }

        $checksum = (string) hash_file('sha256', $path);

        // A retry of an upload that already arrived.
        if ($existing = $this->alreadyReceived($claims, $checksum)) {
            return $existing;
        }

        $head = (string) @file_get_contents($path, false, null, 0, FileSniffer::HEAD_BYTES);
        $sniffed = FileSniffer::sniff($head, $file->getClientOriginalName());

        if (! $sniffed->isAccepted() || ! in_array($sniffed->kind, (array) config('photos.upload.accepted'), true)) {
            throw new UploadRefused($sniffed->refusal ?? 'unknown');
        }

        /** @var string $kind */
        $kind = $sniffed->kind;
        $header = ImageHeader::read($path, $kind) ?? throw new UploadRefused('unreadable');
        $this->checkPixels($header);
        $this->checkDecodes($path, $kind, $header);

        $lock = Cache::lock('photo-upload:'.$claims->uploadId, max(30, (int) config('photos.upload.lock_seconds', 300)));

        try {
            return $lock->block(max(0, (int) config('photos.upload.lock_wait_seconds', 30)), function () use ($claims, $file, $path, $kind, $sniffed, $bytes, $checksum, $header): ReceivedPhoto {
                // The same upload, sent again while this one waited for the lock.
                if ($existing = $this->alreadyReceived($claims, $checksum)) {
                    return $existing;
                }

                $sourcePath = $this->sources->add($path, $kind === FileSniffer::JPEG ? 'jpg' : $kind, $checksum);

                return $this->record($claims, $file, $sourcePath, (string) $sniffed->mimeType, $bytes, $checksum, $header);
            });
        } catch (LockTimeoutException) {
            // Still being received from an earlier sending: ask again later.
            throw new UploadRefused('not_sent', 409);
        }
    }

    private function alreadyReceived(TicketClaims $claims, string $checksum): ?ReceivedPhoto
    {
        $existing = Photograph::withTrashed()->where('upload_id', $claims->uploadId)->first();

        if ($existing === null) {
            return null;
        }

        if (! $existing->belongsToOwner($claims->owner) || $existing->checksum_sha256 !== $checksum) {
            throw new UploadRefused('ticket_used', 409);
        }

        return new ReceivedPhoto($existing, $this->duplicatesOf($existing), replayed: true);
    }

    private function checkPixels(ImageHeader $header): void
    {
        $maxPixels = (int) config('photos.upload.max_pixels');
        $maxSide = (int) config('photos.upload.max_side');

        if ($header->pixels() > $maxPixels) {
            throw new UploadRefused('too_many_pixels', 422, [
                'pixels' => (string) round($header->pixels() / 1_000_000, 1),
                'limit' => (string) round($maxPixels / 1_000_000),
            ]);
        }

        if ($header->longestSide() > $maxSide) {
            throw new UploadRefused('too_long', 422, ['side' => $header->longestSide(), 'limit' => $maxSide]);
        }
    }

    private function checkDecodes(string $path, string $kind, ImageHeader $header): void
    {
        if ($kind === FileSniffer::JPEG && ! JpegStructure::isComplete($path)) {
            throw new UploadRefused('unreadable');
        }

        if ($kind !== FileSniffer::JPEG && $header->pixels() > (int) config('photos.upload.decode_check_max_pixels')) {
            // Decoded first by the queued job, which marks it failed if it cannot be.
            return;
        }

        try {
            $this->converter->assertDecodes($path, $kind);
        } catch (ConversionFailed $failed) {
            throw new UploadRefused($failed->reason === 'too_big' ? 'too_many_pixels' : 'unreadable', 422, [
                'pixels' => (string) round($header->pixels() / 1_000_000, 1),
                'limit' => (string) round((int) config('photos.upload.max_pixels') / 1_000_000),
            ]);
        }
    }

    private function record(
        TicketClaims $claims,
        UploadedFile $file,
        string $sourcePath,
        string $mimeType,
        int $bytes,
        string $checksum,
        ImageHeader $header,
    ): ReceivedPhoto {
        $owner = $claims->owner;

        try {
            $photo = DB::transaction(function () use ($claims, $owner, $file, $sourcePath, $mimeType, $bytes, $checksum, $header): Photograph {
                // Her saves of the piece take the same lock: photographs are
                // added one at a time, at the end.
                $locked = $owner->newQuery()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
                $column = Photograph::ownerColumn($owner);
                $last = Photograph::query()->where($column, $owner->getKey())->max('position');

                $photo = new Photograph;
                $photo->forceFill([
                    $column => $owner->getKey(),
                    'state' => $locked->isOnSite() ? PhotoState::Staged : PhotoState::Live,
                    'position' => $last === null ? 0 : ((int) $last) + 1,
                    'source_path' => $sourcePath,
                    'original_name' => $this->cleanName($file->getClientOriginalName()),
                    'mime_type' => $mimeType,
                    'byte_size' => $bytes,
                    'checksum_sha256' => $checksum,
                    'width' => $header->width(),
                    'height' => $header->height(),
                    'upload_id' => $claims->uploadId,
                    'uploaded_by' => $claims->user->id,
                ])->save();

                ActivityRecorder::record(ActivityAction::PhotoAdded, $locked, $owner->photoOwnerLabel(), $claims->user);
                GeneratePhotoSizes::queueFor($photo);

                return $photo;
            });
        } catch (UniqueConstraintViolationException) {
            // The same upload, sent twice at once, past the lock (it expired):
            // the other one recorded it. The file this one stored stays on
            // the originals disk, unused, and photos:reconcile reports it.
            return $this->alreadyReceived($claims, $checksum) ?? throw new UploadRefused('not_sent', 409);
        }

        return new ReceivedPhoto($photo, $this->duplicatesOf($photo), replayed: false);
    }

    /**
     * Other photographs of the same piece with the same checksum.
     *
     * @return Collection<int, Photograph>
     */
    private function duplicatesOf(Photograph $photo): Collection
    {
        $column = match (true) {
            $photo->artwork_id !== null => 'artwork_id',
            $photo->page_id !== null => 'page_id',
            default => 'series_id',
        };

        return Photograph::withTrashed()
            ->where($column, $photo->getAttribute($column))
            ->where('checksum_sha256', $photo->checksum_sha256)
            ->whereKeyNot($photo->id)
            ->inOrder()
            ->get();
    }

    /**
     * The name as she knows it: the last part only, at most 255 characters,
     * without control characters (C0 and C1), line and paragraph
     * separators, or invisible format characters such as the controls that
     * reverse the direction of text (as PersonName), which could make the
     * name read as something else in the studio or a command's output.
     */
    private function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace(['/[\p{Cc}\p{Zl}\p{Zp}]+/u', PersonName::FORMAT], '', $name);

        return mb_substr($name !== '' ? $name : 'photo', 0, 255);
    }

    /**
     * @return array<string, string>
     */
    private function sizeWords(int $bytes): array
    {
        return [
            'size' => Number::fileSize($bytes, precision: 1),
            'limit' => Number::fileSize((int) config('photos.upload.max_bytes')),
        ];
    }
}
