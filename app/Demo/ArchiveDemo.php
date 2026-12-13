<?php

namespace App\Demo;

use App\Catalog\Archive\ArchiveReader;
use App\Catalog\Archive\PhotoFileCheck;
use App\Catalog\Archive\PhotoFileRefused;
use App\Catalog\Archive\SubjectMap;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Models\Subject;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\PhotoSizes;
use App\Photos\SourceStore;
use App\Saving\ArtworkForm;
use App\Saving\ValidationLevel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * `php artisan demo:catalog` (D-138; Phase 4 plan, section 11): fills a
 * development copy of the site with pieces from the owner's real artwork
 * archive, so the public pages can be judged with real work in them. For
 * the developer's own machine only; the authoritative import is Phase 6 and
 * will bring everything as drafts for the artist to confirm.
 *
 * The archive is only read (App\Catalog\Archive\ArchiveReader). Each file
 * is checked as an upload is checked and against the ledger's checksum
 * (PhotoFileCheck), kept byte for byte by SourceStore, given its sizes by
 * PhotoSizes at once, and made public by PhotoPublisher when its piece is
 * published: the same code as an upload, with nothing bypassed.
 *
 * Every record is marked. A piece's `source_ref` is the mark followed by
 * the archive's permanent identifier (`archive-demo:ART-0001`); a
 * photograph's adds its own (`archive-demo:ART-0001/IMG-0001`), since one
 * photograph in the archive may show several pieces and the site keeps a
 * copy for each. The mark is the only thing removal looks at.
 *
 * What the ledger states is kept apart from what is inferred here, and each
 * piece's private note says which is which:
 *
 * - From the ledger: identifier, title (with how far it is confirmed),
 *   category, support and medium where stated without a doubt attached,
 *   the cataloguers' notes, which photographs show the piece, the
 *   preferred one, and each view's name.
 * - Inferred for demonstration: the collection (CollectionMap) and
 *   subjects (SubjectMap), both the steward's mapping; photograph labels
 *   (ViewLabels), from the view name, and descriptions, from the title
 *   alone (a label is hers, for the studio only: D-241); that
 *   the piece is on the site, not for sale, and perhaps featured.
 * - Never invented: dates, sizes, prices, descriptions of the work.
 *
 * Running it again adds pieces that are missing and finishes one a stopped
 * run left half made. A piece that exists is otherwise left exactly as it
 * is, whatever was done to it in the studio, and one in the trash stays
 * there. Removal moves the marked pieces to the trash, as the studio does,
 * and deletes nothing (D-064, D-125).
 */
final class ArchiveDemo
{
    public const MARK = 'archive-demo:';

    public function __construct(
        private readonly ArchiveSelection $selection,
        private readonly SubjectMap $subjectMap,
        private readonly PhotoFileCheck $files,
        private readonly SourceStore $sources,
        private readonly PhotoSizes $sizes,
        private readonly ArtworkForm $form,
    ) {}

    /**
     * @param  int|null  $limit  How many pieces; null for every piece that can be shown.
     *
     * @throws RuntimeException when the collections and subjects are not seeded
     */
    public function run(ArchiveReader $reader, ?int $limit, int $photosPerPiece, bool $dryRun): ArchiveDemoReport
    {
        // Removed collections too: the map names the seeded ones by their
        // address, and a piece filed under a removed one comes back with it.
        $collections = Category::withTrashed()->get()->keyBy('slug');
        $subjects = Subject::query()->get()->keyBy('slug');

        if ($collections->count() < 3 || $subjects->isEmpty()) {
            throw new RuntimeException('The collections and subjects are missing. Run `php artisan db:seed` first.');
        }

        $report = new ArchiveDemoReport($dryRun);
        $chosen = $this->selection->choose($reader, $limit, $photosPerPiece);

        foreach ($chosen['left_out'] as $reason => $count) {
            $report->count('left out', $reason, $count);
        }

        foreach ($chosen['unmapped_categories'] as $category => $count) {
            $report->count('unmapped categories', $category, $count);
        }

        foreach ($chosen['pieces'] as $plan) {
            $collection = $collections->get($plan->collection);

            if ($collection === null) {
                $report->count('left out', 'collection not on this site');

                continue;
            }

            $report->count('chosen', 'in '.$collection->name);

            foreach (['reverse' => 'with a reverse view', 'ready' => 'with a production-ready photograph', 'wide' => 'wide', 'tall' => 'tall', 'multi' => 'with three or more views', 'small' => 'with a small cover photograph'] as $trait => $words) {
                $report->count('chosen', $words, $plan->has($trait) ? 1 : 0);
            }

            $this->ensure($reader, $plan, $collection, $subjects, $report);
        }

        foreach ($reader->problems() as $problem => $count) {
            $report->count('ledger problems', $problem, $count);
        }

        return $report;
    }

    /**
     * Moves every piece this command made to the trash, unless it is there
     * already, and nothing else. Returns how many were moved.
     */
    public function remove(): int
    {
        $moved = 0;

        foreach (self::query()->get() as $piece) {
            // Checked again on each row: only marked pieces are touched.
            if (! str_starts_with((string) $piece->source_ref, self::MARK)) {
                continue;
            }

            $piece->delete();
            $moved++;
        }

        return $moved;
    }

    /**
     * Brings back every marked piece that is in the trash, as "Restore"
     * does in the studio. Returns how many came back.
     */
    public function restore(): int
    {
        $restored = 0;

        foreach (self::query()->onlyTrashed()->get() as $piece) {
            if (! str_starts_with((string) $piece->source_ref, self::MARK)) {
                continue;
            }

            $piece->restore();
            $restored++;
        }

        return $restored;
    }

    /**
     * The pieces this command made, by their mark, not in the trash.
     *
     * @return Builder<Artwork>
     */
    public static function query(): Builder
    {
        return Artwork::query()->where('source_ref', 'like', self::MARK.'%');
    }

    public static function reference(string $artworkId, ?string $photoId = null): string
    {
        return self::MARK.$artworkId.($photoId !== null ? '/'.$photoId : '');
    }

    /**
     * @param  Collection<string, Subject>  $subjects
     */
    private function ensure(ArchiveReader $reader, ArchivePiecePlan $plan, Category $collection, Collection $subjects, ArchiveDemoReport $report): void
    {
        $artwork = $plan->artwork;
        $reference = self::reference($artwork->id);
        $piece = Artwork::withTrashed()->where('source_ref', $reference)->first();

        if ($piece !== null && $piece->trashed()) {
            $report->count('pieces', 'in the trash, left there');
            $report->detail("{$artwork->id}: in the trash, left there");

            return;
        }

        if ($piece !== null && ! $this->isUnfinished($piece)) {
            $report->count('pieces', 'existing');

            return;
        }

        $mapped = $this->subjectMap->subjectsFor($artwork->subjectTags);

        foreach ($mapped['unmapped'] as $tag) {
            $report->count('unmapped tags', $tag);
        }

        foreach ($plan->photoSkips as $reason => $count) {
            $report->count('photographs skipped', $reason, $count);
        }

        if ($report->dryRun) {
            $this->rehearse($reader, $plan, $piece, $report);

            return;
        }

        $made = $piece === null;
        $piece ??= $this->create($plan, $collection, $subjects, $mapped);
        $added = 0;
        $position = (int) Photograph::withTrashed()->where('artwork_id', $piece->id)->max('position');
        $position = Photograph::withTrashed()->where('artwork_id', $piece->id)->exists() ? $position + 1 : 0;

        foreach ($plan->photos as $photoPlan) {
            if ($this->addPhoto($reader, $piece, $photoPlan, $position, $report)) {
                $added++;
                $position++;
            }
        }

        // A piece with a reverse view gets its two sides for "Turn it
        // over", as she would choose them in the studio (D-297).
        FacesFromLabels::apply($piece);

        $published = $this->publishIfComplete($piece, $report);

        $report->count('pieces', match (true) {
            $made => 'created',
            $added > 0 || $published => 'completed',
            default => 'existing',
        });

        if ($published) {
            $report->count('pieces', 'on the site');
            $report->count('pieces', 'featured (a demonstration choice)', $piece->is_featured ? 1 : 0);
        }
    }

    /**
     * A piece this command began and nobody has touched: still a draft
     * that was never on the site and never saved from the studio. Only
     * such a piece is taken up again.
     */
    private function isUnfinished(Artwork $piece): bool
    {
        return $piece->status === ListingStatus::Draft
            && $piece->published_at === null
            && $piece->slug === null
            && $piece->last_save_id === null;
    }

    /**
     * A dry run of one piece: the same checks of the same files, and
     * nothing written.
     */
    private function rehearse(ArchiveReader $reader, ArchivePiecePlan $plan, ?Artwork $piece, ArchiveDemoReport $report): void
    {
        $usable = 0;
        $checksums = [];

        foreach ($plan->photos as $photoPlan) {
            $photo = $photoPlan->photo;

            if (Photograph::withTrashed()->where('source_ref', self::reference($plan->artwork->id, $photo->id))->exists()) {
                $usable++;

                continue;
            }

            try {
                $checked = $this->files->inspect($reader->fileOf($photo), $photo->sha256);
            } catch (PhotoFileRefused $refused) {
                $this->refuse($report, $plan->artwork->id, $photo->id, $refused->reason);

                continue;
            }

            if (in_array($checked->sha256, $checksums, true)) {
                $this->refuse($report, $plan->artwork->id, $photo->id, 'duplicate');

                continue;
            }

            $checksums[] = $checked->sha256;
            $usable++;
            $report->count('photographs', 'would be imported');
        }

        $report->count('pieces', $piece === null ? 'would be created' : 'would be completed');

        if ($usable > 0) {
            $report->count('pieces', 'would go on the site');
            $report->count('pieces', 'would be featured (a demonstration choice)', $plan->featured && $piece === null ? 1 : 0);
        } else {
            $report->count('pieces left as drafts', 'no photograph could be used');
            $report->detail("{$plan->artwork->id}: would stay a draft, no photograph could be used");
        }
    }

    /**
     * @param  Collection<string, Subject>  $subjects
     * @param  array{subjects: list<string>, unmapped: list<string>}  $mapped
     */
    private function create(ArchivePiecePlan $plan, Category $collection, Collection $subjects, array $mapped): Artwork
    {
        $artwork = $plan->artwork;
        $known = array_values(array_filter($mapped['subjects'], fn (string $slug): bool => $subjects->has($slug)));

        /** @var Artwork $piece */
        $piece = DB::transaction(function () use ($plan, $artwork, $collection, $subjects, $known, $mapped): Artwork {
            $piece = new Artwork;
            $piece->fill([
                'category_id' => $collection->id,
                'title' => mb_substr($artwork->title, 0, ArtworkForm::TITLE_MAX),
                'availability' => Availability::NotForSale,
                'medium' => self::stated($artwork->medium),
                'support' => self::stated($artwork->support),
                'is_featured' => $plan->featured,
                'private_note' => $this->note($plan, $collection, array_map(fn (string $slug): string => (string) $subjects->get($slug)?->name, $known), $mapped['unmapped']),
            ]);
            $piece->forceFill(['source_ref' => self::reference($artwork->id)])->save();
            $piece->subjects()->sync(array_map(fn (string $slug): int => (int) $subjects->get($slug)?->id, $known));

            return $piece;
        });

        return $piece;
    }

    /**
     * Checks one file and adds it to the piece through the source store
     * and the size generation. Returns whether a photograph was added.
     */
    private function addPhoto(ArchiveReader $reader, Artwork $piece, ArchivePhotoPlan $plan, int $position, ArchiveDemoReport $report): bool
    {
        $photo = $plan->photo;
        $artworkId = substr((string) $piece->source_ref, strlen(self::MARK));
        $reference = self::reference($artworkId, $photo->id);

        if (Photograph::withTrashed()->where('source_ref', $reference)->exists()) {
            $report->count('photographs', 'existing');

            return false;
        }

        try {
            $checked = $this->files->inspect($reader->fileOf($photo), $photo->sha256);
        } catch (PhotoFileRefused $refused) {
            $this->refuse($report, $artworkId, $photo->id, $refused->reason);

            return false;
        }

        // The same file already on this piece, as an upload would report it.
        if (Photograph::withTrashed()->where('artwork_id', $piece->id)->where('checksum_sha256', $checked->sha256)->exists()) {
            $this->refuse($report, $artworkId, $photo->id, 'duplicate');

            return false;
        }

        $label = $plan->label !== null ? mb_substr($plan->label, 0, (int) config('photos.label_max', 100)) : null;
        $sourcePath = $this->sources->add($checked->path, $checked->extension, $checked->sha256);

        $row = new Photograph;
        $row->forceFill([
            'artwork_id' => $piece->id,
            'state' => PhotoState::Live,
            'position' => $position,
            'label' => $label,
            // From the title alone: her label is a working word for the
            // studio and never reaches a visitor (D-241), not even through
            // the description. Rows imported before this keep theirs.
            'alt_text' => 'Photograph of '.$piece->title,
            'source_path' => $sourcePath,
            'original_name' => mb_substr(basename($photo->path), 0, 255),
            'mime_type' => $checked->mimeType,
            'byte_size' => $checked->bytes,
            'checksum_sha256' => $checked->sha256,
            'width' => $checked->width,
            'height' => $checked->height,
            'source_ref' => $reference,
        ])->save();

        $report->count('photographs', 'imported');

        // At once, through the same code as the queued job.
        try {
            $this->sizes->generate($row);
        } catch (ConversionFailed $failed) {
            $this->sizes->markFailed($row, $failed->reason);
            $report->count('photographs', 'imported but could not be prepared for the site');
            $report->detail("{$artworkId} {$photo->id}: kept, but its sizes could not be made ({$failed->reason})");
        }

        return true;
    }

    /**
     * Puts the piece on the site if it passes what the studio's editor
     * asks of a piece before publishing (ArtworkForm at publish level): a
     * title, a collection, a photograph that is ready, a description of
     * every photograph. Otherwise it stays a draft and the report says why.
     */
    private function publishIfComplete(Artwork $piece, ArchiveDemoReport $report): bool
    {
        if ($piece->status !== ListingStatus::Draft) {
            return false;
        }

        $piece->refresh();
        $artworkId = substr((string) $piece->source_ref, strlen(self::MARK));

        $values = $this->form->values($piece);
        $validator = Validator::make($values, $this->form->rules($piece, ValidationLevel::Publish), $this->form->messages());

        if ($validator->fails()) {
            $field = explode('.', (string) array_key_first($validator->errors()->toArray()))[0];
            $reason = $field === 'photos' ? 'no photograph could be used' : "the studio's publishing rules ask for more ({$field})";
            $report->count('pieces left as drafts', $reason);
            $report->detail("{$artworkId}: left as a draft, {$reason}");

            return false;
        }

        $piece->publish();

        return true;
    }

    private function refuse(ArchiveDemoReport $report, string $artworkId, string $photoId, string $reason): void
    {
        $words = match ($reason) {
            'missing' => 'file not found in the archive',
            'too_large' => 'larger than the upload limit',
            'checksum_mismatch' => 'checksum differs from the ledger',
            'wrong_kind' => 'not a JPEG, PNG or WebP',
            'too_many_pixels' => 'more pixels than the upload limit',
            'too_long' => 'longer than the upload limit',
            'duplicate' => 'the same file is already on the piece',
            default => 'could not be read as an image',
        };

        $report->count('photographs skipped', $words);
        $report->detail("{$artworkId} {$photoId}: skipped, {$words}");
    }

    /**
     * A ledger value fit for a public field: stated plainly, with no doubt
     * attached. The cataloguers mark an uncertain value in brackets
     * ("(unverified)", "(owner believes)"); such a value stays in the
     * private note only.
     */
    private static function stated(string $value): ?string
    {
        if ($value === '' || str_contains($value, '(') || str_contains($value, '?')) {
            return null;
        }

        return mb_substr(mb_strtoupper(mb_substr($value, 0, 1)).mb_substr($value, 1), 0, ArtworkForm::DETAIL_MAX);
    }

    /**
     * The private note: what came from the ledger and what was inferred.
     *
     * @param  list<string>  $subjectNames
     * @param  list<string>  $unmappedTags
     */
    private function note(ArchivePiecePlan $plan, Category $collection, array $subjectNames, array $unmappedTags): string
    {
        $artwork = $plan->artwork;
        $or = fn (string $value, string $otherwise = 'not recorded'): string => $value !== '' ? $value : $otherwise;

        $lines = [
            'Demonstration data from the artwork archive, made by `php artisan demo:catalog` for local evaluation. Not checked by the artist.',
            '',
            'FROM THE ARCHIVE\'S LEDGER',
            "Identifier: {$artwork->id}",
            'Title: as in the ledger; status "'.$or($artwork->titleStatus, 'not stated').'"'.($artwork->titleIsConfirmed() ? '' : ', not confirmed by the artist'),
            "Category: {$artwork->category}",
            'Support: '.$or($artwork->support).(self::stated($artwork->support) === null && $artwork->support !== '' ? ' (doubtful, so not shown)' : ''),
            'Medium: '.$or($artwork->medium).(self::stated($artwork->medium) === null && $artwork->medium !== '' ? ' (doubtful, so not shown)' : ''),
            'Tags: '.$or(implode('; ', $artwork->subjectTags), 'none'),
            'Date, size, price: not recorded in the archive; none invented.',
            '',
            'INFERRED FOR DEMONSTRATION, NOT CONFIRMED',
            "Collection: {$collection->name} (from the category)",
            'Subjects: '.$or(implode(', ', $subjectNames), 'none').' (from the tags'.($unmappedTags !== [] ? '; no subject for: '.implode('; ', $unmappedTags) : '').')',
            'Photographs: labels from the ledger\'s view names; descriptions made from the title alone.',
            'On the site, not for sale'.($plan->featured ? ', featured' : '').': demonstration choices.',
        ];

        $note = implode("\n", $lines);

        if ($artwork->notes !== '') {
            $room = ArtworkForm::PRIVATE_NOTE_MAX - mb_strlen($note) - 40;

            if ($room > 40) {
                $ledger = mb_strlen($artwork->notes) > $room ? mb_substr($artwork->notes, 0, $room - 1).'…' : $artwork->notes;
                $note .= "\n\nCATALOGUERS' NOTES (ledger)\n".$ledger;
            }
        }

        return mb_substr($note, 0, ArtworkForm::PRIVATE_NOTE_MAX);
    }
}
