<?php

namespace App\Atelier;

use App\Enums\ActivityAction;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Photos\DerivativeStore;
use App\Photos\PhotoPublisher;
use App\Saving\ArtworkForm;
use App\Saving\ValidationLevel;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use Illuminate\Support\Facades\Validator;

/**
 * `php artisan atelier:publish` (D-294): puts on the site the drafts that
 * came from Atelier Catalog and are ready, with the site's own publish().
 *
 * A draft is ready when it has never been published; when the last
 * package that made or changed it recorded it as complete (ImportRecords:
 * without that record, a piece that got two of its three photos would
 * look ready); when every one of its photos is prepared; and when it
 * passes what the studio's editor asks of a piece before publishing
 * (ArtworkForm at publish level). A complete draft the owner then
 * improved in the studio is ready too. One that was incomplete is
 * published in the studio, by hand.
 *
 * Each piece is published under a lock on its row, after checking again,
 * and skipped if it changed since it was listed. Its public photo copies
 * are then made and checked. Should a run stop between the two, the next
 * run's repair() completes them, as photos:reconcile does every hour.
 */
final class CatalogPublication
{
    public function __construct(
        private readonly ImportRecords $records,
        private readonly ArtworkForm $form,
        private readonly PhotoPublisher $publisher,
        private readonly DerivativeStore $derivatives,
    ) {}

    /**
     * Completes the public photo copies of the pieces from Atelier that
     * are on the site. Returns the numbers (or, without a record, the
     * site's own ids) of pieces whose copies are still not all there.
     *
     * @return array{pieces: int, lacking: list<string>}
     */
    public function repair(): array
    {
        $lacking = [];
        $count = 0;

        foreach (Artwork::query()->published()->where('source_ref', 'like', CatalogImport::MARK.'%')->orderBy('id')->lazyById(100) as $artwork) {
            $count++;
            $this->publisher->syncOwner($artwork);

            if (! $this->copiesAreThere($artwork)) {
                $lacking[] = $this->numberOf($artwork);
            }
        }

        return ['pieces' => $count, 'lacking' => $lacking];
    }

    /**
     * The drafts from Atelier that were never published, each with
     * whether it is ready and, if not, why.
     *
     * @param  list<string>  $except  Piece numbers to leave out.
     * @return list<array{id: int, number: string, version: int, why: string|null}>
     */
    public function candidates(array $except = []): array
    {
        $list = [];

        $drafts = Artwork::query()
            ->where('source_ref', 'like', CatalogImport::MARK.'%')
            ->where('status', ListingStatus::Draft)
            ->whereNull('published_at')
            ->orderBy('id')
            ->get();

        foreach ($drafts as $artwork) {
            $number = $this->numberOf($artwork);

            $list[] = [
                'id' => (int) $artwork->id,
                'number' => $number,
                'version' => $artwork->lock_version,
                'why' => in_array($number, $except, true) ? 'left out with --except' : $this->whyNot($artwork),
            ];
        }

        usort($list, fn (array $a, array $b): int => strnatcmp($a['number'], $b['number']));

        return $list;
    }

    /**
     * Publishes one listed piece, if it is still as it was listed.
     *
     * @param  array{id: int, number: string, version: int, why: string|null}  $candidate
     * @return 'published'|'changed'|'published, but its photo copies are not all there yet'
     */
    public function publish(array $candidate): string
    {
        /** @var 'published'|'changed' $outcome */
        $outcome = ReadCommittedTransaction::run(function () use ($candidate): string {
            $artwork = Artwork::query()->whereKey($candidate['id'])->lockForUpdate()->first();

            if ($artwork === null
                || $artwork->lock_version !== $candidate['version']
                || $artwork->status !== ListingStatus::Draft
                || $artwork->published_at !== null
                || $this->whyNot($artwork) !== null) {
                return 'changed';
            }

            $artwork->publish(ifVersion: $candidate['version']);
            ActivityRecorder::record(ActivityAction::Published, $artwork, CatalogImport::logLine($candidate['number']));

            return 'published';
        });

        if ($outcome !== 'published') {
            return $outcome;
        }

        $artwork = Artwork::query()->whereKey($candidate['id'])->firstOrFail();
        $this->publisher->syncOwner($artwork);

        return $this->copiesAreThere($artwork) ? 'published' : 'published, but its photo copies are not all there yet';
    }

    /**
     * Why a draft is not ready to publish, or null when it is.
     */
    private function whyNot(Artwork $artwork): ?string
    {
        $record = $this->records->lastChange(self::pieceId($artwork));

        if ($record === null) {
            return 'no package recorded making it';
        }

        if ($record['state'] !== 'complete') {
            $photos = implode(', ', array_map(fn (array $photo): string => (string) ($photo['number'] ?? '?'), $record['photos']));

            return 'its last import was incomplete'.($photos !== '' ? " ({$photos})" : '').'; bring the package in again, or publish it in the studio';
        }

        $photos = Photograph::query()->where('artwork_id', $artwork->id)->where('state', PhotoState::Live)->get();

        foreach ($photos as $photo) {
            if ($photo->sizes_state !== SizesState::Ready || ! $photo->hasSizes() || ! $this->derivatives->complete($photo)) {
                return 'a photo is not prepared yet';
            }
        }

        $validator = Validator::make(
            $this->form->values($artwork),
            $this->form->rules($artwork, ValidationLevel::Publish),
            $this->form->messages(),
        );

        if ($validator->fails()) {
            $field = explode('.', (string) array_key_first($validator->errors()->toArray()))[0];

            return "the studio's publishing rules ask for more ({$field})";
        }

        return null;
    }

    /**
     * Whether every photo of a piece on the site that should be public
     * has all its public copies.
     */
    private function copiesAreThere(Artwork $artwork): bool
    {
        $photos = Photograph::query()->where('artwork_id', $artwork->id)->where('state', PhotoState::Live)->get();

        foreach ($photos as $photo) {
            if (! $this->publisher->shouldBePublic($photo)) {
                return false;
            }

            foreach (array_keys($photo->sizes ?? []) as $size) {
                if (! $this->publisher->disk()->exists($this->publisher->publicPath($photo->public_token, (string) $size))) {
                    return false;
                }
            }
        }

        return $photos->isNotEmpty();
    }

    private function numberOf(Artwork $artwork): string
    {
        $number = $this->records->lastChange(self::pieceId($artwork))['number'] ?? '';

        return $number !== '' ? $number : 'piece '.$artwork->id.' (no number on record)';
    }

    private static function pieceId(Artwork $artwork): string
    {
        return substr((string) $artwork->source_ref, strlen(CatalogImport::MARK));
    }
}
