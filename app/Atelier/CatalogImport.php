<?php

namespace App\Atelier;

use App\Enums\ActivityAction;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Models\Subject;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\DerivativeStore;
use App\Photos\PhotoPublisher;
use App\Photos\PhotoSizes;
use App\Photos\SourceStore;
use App\Support\ActivityRecorder;
use App\Support\DeploymentTarget;
use App\Support\ReadCommittedTransaction;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * `php artisan atelier:import` (D-276 to D-279, D-294): brings the pieces
 * and photos of an Atelier Catalog package onto the site as drafts.
 * docs/plans/atelier-catalog-sync.md has the package format and the rules.
 *
 * It goes one way and only fills the site. A piece is found by Atelier's
 * hidden ID alone, kept in `source_ref` as `atelier:<id>` (a photo's as
 * `atelier:<piece id>/<photo id>`), with trashed rows included; never by
 * title, file name or fingerprint.
 *
 * - A piece that is not there is made: a draft, shown only, not for sale.
 * - An untouched draft (never published, never saved in the studio, and
 *   holding no photo of the studio's) is made to match the package. A
 *   photo no longer in the package is removed as the studio removes one:
 *   kept, and to be had back from "Removed photos".
 * - A piece saved in the studio, published now or before, or in the
 *   trash is left exactly as it is, and listed.
 *
 * Each photo passes the check an upload passes (PackageReader), is kept
 * byte for byte by SourceStore, and is given its sizes at once by
 * PhotoSizes: the same code as an upload, and no queue. One photo that
 * fails does not stop the rest; its piece is recorded as incomplete and
 * atelier:publish will not publish it.
 *
 * Every change to a piece is made under a lock on its row, after checking
 * again that it is still an untouched draft, and moves `lock_version` on,
 * so an editor open at that moment is told the piece changed. No picture
 * is converted inside a transaction. Of an existing piece it never
 * changes a price, availability, sales method, print, thumbnail, label or
 * address.
 */
final class CatalogImport
{
    public const MARK = 'atelier:';

    public function __construct(
        private readonly ImportRecords $records,
        private readonly SourceStore $sources,
        private readonly PhotoSizes $sizes,
        private readonly DerivativeStore $derivatives,
    ) {}

    public static function reference(string $pieceId, ?string $photoId = null): string
    {
        return self::MARK.$pieceId.($photoId !== null ? '/'.$photoId : '');
    }

    /**
     * Checks the package against what only the website knows, and says
     * what bringing it in would do to each piece. Writes nothing.
     *
     * @return array{pieces: list<array{piece: PackagePiece, would: 'make'|'match'|'leave', why: string|null}>, notices: list<string>, not_in_package: list<array{id: string, number: string|null}>}
     *
     * @throws PackageRefused
     */
    public function plan(Package $package, string $site, bool $allowOlder = false): array
    {
        $problems = [];

        if ($package->practice && $site !== DeploymentTarget::DEVELOPMENT) {
            $problems[] = "This is a practice package. Only a development site accepts those; this is {$site}.";
        }

        $earlier = $this->records->result($package->id);

        if ($earlier !== null && ($earlier['catalog_sha256'] ?? null) !== $package->catalogSha256) {
            $problems[] = 'A package with this id was brought in before with other contents. A changed catalog needs a new package.';
        }

        $newest = $this->records->newestOther($package->id);

        if ($newest !== null && $package->madeAt < $newest && ! $allowOlder) {
            $problems[] = "This package was made at {$package->madeAt}, before one already brought in ({$newest}). It could put old details back into untouched drafts. Give --older to bring it in all the same.";
        }

        $collections = Category::withTrashed()->get()->keyBy('slug');
        $subjects = Subject::withTrashed()->get()->keyBy('slug');
        $missing = [];

        foreach ($package->pieces as $piece) {
            $collection = $collections->get($piece->collection);

            if ($collection === null || $collection->trashed()) {
                $missing['collection "'.$piece->collection.'"'][] = $piece->number;
            }

            foreach ($piece->subjects as $slug) {
                $subject = $subjects->get($slug);

                if ($subject === null || $subject->trashed()) {
                    $missing['subject "'.$slug.'"'][] = $piece->number;
                }
            }
        }

        foreach ($missing as $what => $numbers) {
            $problems[] = "The {$what} is not on this site, or was removed (".self::some($numbers).'). Add it in Site settings first.';
        }

        if ($problems !== []) {
            throw new PackageRefused($problems);
        }

        $notices = [];
        $before = $this->records->numbersBefore($package->id);
        $ids = [];

        foreach ($package->pieces as $piece) {
            $ids[$piece->id] = true;

            if (isset($before[$piece->number]) && $before[$piece->number] !== $piece->id) {
                $notices[] = "{$piece->number} was another piece's number in an earlier package: the catalog was restored, or a draft was deleted there. It is brought in as a piece of its own.";
            }
        }

        $existing = Artwork::withTrashed()->where('source_ref', 'like', self::MARK.'%')->get()->keyBy('source_ref');
        $plan = [];

        foreach ($package->pieces as $piece) {
            $artwork = $existing->get(self::reference($piece->id));
            $why = $artwork !== null ? $this->whyLeft($artwork) : null;

            $plan[] = ['piece' => $piece, 'would' => $artwork === null ? 'make' : ($why === null ? 'match' : 'leave'), 'why' => $why];
        }

        $absent = [];
        $numbers = array_flip($before);

        foreach ($existing as $reference => $artwork) {
            $id = substr((string) $reference, strlen(self::MARK));

            if (! isset($ids[$id])) {
                $absent[] = ['id' => $id, 'number' => $this->records->lastChange($id)['number'] ?? $numbers[$id] ?? null];
            }
        }

        return ['pieces' => $plan, 'notices' => $notices, 'not_in_package' => $absent];
    }

    /**
     * Brings the package in. plan() must have accepted it first.
     *
     * @param  list<array{id: string, number: string|null}>  $notInPackage  From plan(), to be recorded.
     * @param  (Closure(PackagePiece, string, string|null, list<array{number: string, id: string, why: string}>): void)|null  $each  Told after each piece: its outcome (made, matched, incomplete or left_alone), why, and the photos that are not complete.
     */
    public function run(Package $package, string $site, array $notInPackage = [], ?Closure $each = null): void
    {
        $this->records->begin($package, $site);

        $collections = Category::withTrashed()->get()->keyBy('slug');
        $subjects = Subject::withTrashed()->get()->keyBy('slug');

        foreach ($package->pieces as $piece) {
            $categoryId = (int) $collections->get($piece->collection)?->id;
            $subjectIds = array_map(fn (string $slug): int => (int) $subjects->get($slug)?->id, $piece->subjects);
            sort($subjectIds);

            [$did, $why, $photos] = $this->bring($package, $piece, $categoryId, $subjectIds);

            $outcome = match (true) {
                $did === 'left_alone' => 'left_alone',
                $photos === [] => 'complete',
                default => 'incomplete',
            };

            $this->records->piece($package->id, $piece, $outcome, $why, $photos, changed: $did !== 'left_alone');

            if ($each !== null) {
                $each($piece, $outcome === 'incomplete' ? 'incomplete' : $did, $why, $photos);
            }
        }

        $this->records->finish($package->id, $notInPackage);
    }

    /**
     * @param  list<int>  $subjectIds
     * @return array{0: 'made'|'matched'|'left_alone', 1: string|null, 2: list<array{number: string, id: string, why: string}>}
     */
    private function bring(Package $package, PackagePiece $piece, int $categoryId, array $subjectIds): array
    {
        $reference = self::reference($piece->id);

        /** @var array{0: 'made'|'matched'|'left_alone', 1: string|null, 2: int} $first */
        $first = ReadCommittedTransaction::run(function () use ($piece, $reference, $categoryId, $subjectIds): array {
            $artwork = Artwork::withTrashed()->where('source_ref', $reference)->lockForUpdate()->first();

            if ($artwork === null) {
                $artwork = new Artwork;
                $artwork->fill($this->fields($piece, $categoryId));
                $artwork->forceFill(['source_ref' => $reference])->save();
                $artwork->subjects()->sync($subjectIds);
                ActivityRecorder::record(ActivityAction::Created, $artwork, self::logLine($piece));

                return ['made', null, (int) $artwork->id];
            }

            $why = $this->whyLeft($artwork);

            if ($why !== null) {
                return ['left_alone', $why, (int) $artwork->id];
            }

            $artwork->fill($this->fields($piece, $categoryId));
            $moved = $artwork->isDirty();
            $artwork->save();

            $current = $artwork->subjects()->pluck('subjects.id')->map(intval(...))->sort()->values()->all();
            $changed = false;

            if ($current !== $subjectIds) {
                $artwork->subjects()->sync($subjectIds);
                $changed = true;
            }

            $changed = $this->matchPhotos($artwork, $piece) || $changed;

            // A change to its subjects or photos alone moves the version too.
            if ($changed && ! $moved) {
                $this->moveVersion($artwork);
            }

            return ['matched', null, (int) $artwork->id];
        });

        [$did, $why, $artworkId] = $first;

        if ($did === 'left_alone') {
            return [$did, $why, []];
        }

        $problems = [];

        foreach ($piece->photos as $position => $photo) {
            try {
                $added = $this->addPhoto($package, $piece, $photo, $artworkId, $position);
            } catch (Throwable $exception) {
                report($exception);
                $problems[$photo->id] = 'it could not be stored';

                continue;
            }

            if ($added === 'interrupted') {
                $why = 'saved in the studio while it was being brought in; the rest is left to the studio';

                break;
            }
        }

        foreach ($piece->photos as $photo) {
            $problem = $problems[$photo->id] ?? $this->prepare($piece, $photo, $artworkId);

            if ($problem !== null) {
                $problems[$photo->id] = $problem;
            }
        }

        $list = [];

        foreach ($piece->photos as $photo) {
            if (isset($problems[$photo->id])) {
                $list[] = ['number' => $photo->number, 'id' => $photo->id, 'why' => $problems[$photo->id]];
            }
        }

        return [$did, $why, $list];
    }

    /**
     * Why an existing piece is not the package's to change, or null when
     * it is an untouched draft: still a draft that was never on the site,
     * never saved from the studio, and with no photo but Atelier's.
     */
    private function whyLeft(Artwork $artwork): ?string
    {
        if ($artwork->trashed()) {
            return 'in the trash';
        }

        if ($artwork->status !== ListingStatus::Draft || $artwork->published_at !== null || $artwork->slug !== null) {
            return $artwork->status === ListingStatus::Published ? 'on the site' : 'was on the site before';
        }

        if ($artwork->last_save_id !== null) {
            return 'saved in the studio';
        }

        $prefix = (string) $artwork->source_ref.'/';

        foreach (Photograph::withTrashed()->where('artwork_id', $artwork->id)->pluck('source_ref') as $reference) {
            if (! is_string($reference) || ! str_starts_with($reference, $prefix)) {
                return 'a photo was added in the studio';
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(PackagePiece $piece, int $categoryId): array
    {
        return [
            'category_id' => $categoryId,
            'title' => $piece->title,
            'summary' => $piece->summary,
            'description' => self::html($piece->description),
            'year' => $piece->date,
            'medium' => $piece->medium,
            'support' => $piece->support,
            'dimensions' => $piece->dimensions,
        ];
    }

    /**
     * A plain description as the site keeps one: escaped, blank lines
     * parting paragraphs, a single line break a `<br>`.
     */
    public static function html(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $paragraphs = preg_split('/\n[ \t]*(?:\n[ \t]*)+/', $text) ?: [];
        $html = '';

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph !== '') {
                $html .= '<p>'.str_replace("\n", '<br>', htmlspecialchars($paragraph, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')).'</p>';
            }
        }

        return $html;
    }

    /**
     * Under the piece's lock: brings the photos it has into line with the
     * package's list. One no longer listed is removed (kept, restorable);
     * one listed again comes back; order and words are the package's. A
     * photo that is not there yet is added afterwards (addPhoto). Returns
     * whether anything changed.
     */
    private function matchPhotos(Artwork $artwork, PackagePiece $piece): bool
    {
        /** @var array<string, array{0: int, 1: PackagePhoto}> $wanted */
        $wanted = [];

        foreach ($piece->photos as $position => $photo) {
            $wanted[self::reference($piece->id, $photo->id)] = [$position, $photo];
        }

        $changed = false;

        /** @var Collection<int, Photograph> $rows */
        $rows = Photograph::withTrashed()->where('artwork_id', $artwork->id)->lockForUpdate()->get();

        foreach ($rows as $row) {
            $listed = $wanted[(string) $row->source_ref] ?? null;

            if ($listed === null) {
                if (! $row->trashed()) {
                    $row->delete();
                    PhotoPublisher::syncAfterCommit($row);
                    $changed = true;
                }

                continue;
            }

            [$position, $photo] = $listed;

            // Another file under the same ID: left as it is; the piece is
            // then recorded as incomplete (prepare()).
            if ($row->checksum_sha256 !== $photo->sha256) {
                continue;
            }

            if ($row->trashed()) {
                $row->restore();
                $changed = true;
            }

            $row->forceFill(['position' => $position, 'alt_text' => $photo->altText, 'caption' => $photo->caption]);

            if ($row->isDirty()) {
                $row->save();
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Adds one photo of the package to its piece, unless it is there:
     * under the piece's lock, after checking again that the piece is still
     * the package's to change. The file was checked by PackageReader.
     *
     * @return 'added'|'there'|'interrupted'
     */
    private function addPhoto(Package $package, PackagePiece $piece, PackagePhoto $photo, int $artworkId, int $position): string
    {
        $reference = self::reference($piece->id, $photo->id);

        if (Photograph::withTrashed()->where('source_ref', $reference)->exists()) {
            return 'there';
        }

        $file = $package->files[$photo->sha256];

        /** @var 'added'|'there'|'interrupted' $outcome */
        $outcome = ReadCommittedTransaction::run(function () use ($photo, $artworkId, $position, $reference, $file): string {
            $artwork = Artwork::withTrashed()->whereKey($artworkId)->lockForUpdate()->firstOrFail();

            if ($this->whyLeft($artwork) !== null) {
                return 'interrupted';
            }

            if (Photograph::withTrashed()->where('source_ref', $reference)->exists()) {
                return 'there';
            }

            $row = new Photograph;
            $row->forceFill([
                'artwork_id' => $artwork->id,
                // Live, never staged: the studio's "Discard changes" removes staged photos.
                'state' => PhotoState::Live,
                'position' => $position,
                'alt_text' => $photo->altText,
                'caption' => $photo->caption,
                'source_path' => $this->sources->add($file->path, $file->extension, $file->sha256),
                'original_name' => $photo->number.'.'.$photo->ext,
                'mime_type' => $file->mimeType,
                'byte_size' => $file->bytes,
                'checksum_sha256' => $file->sha256,
                'width' => $file->width,
                'height' => $file->height,
                'source_ref' => $reference,
            ])->save();

            $this->moveVersion($artwork);

            return 'added';
        });

        return $outcome;
    }

    /**
     * Makes the sizes of one of the package's photos if it has none, and
     * says what keeps it from being complete, or null when it is there
     * with its sizes. Outside any transaction: this is the long work.
     */
    private function prepare(PackagePiece $piece, PackagePhoto $photo, int $artworkId): ?string
    {
        $row = Photograph::withTrashed()->where('source_ref', self::reference($piece->id, $photo->id))->first();

        if ($row === null || $row->artwork_id !== $artworkId) {
            return 'it was not added';
        }

        if ($row->checksum_sha256 !== $photo->sha256) {
            return 'the site has another file under this photo\'s ID; left as it is';
        }

        if ($row->trashed()) {
            return 'it is among the removed photos';
        }

        if ($row->hasSizes() && $this->derivatives->complete($row)) {
            return null;
        }

        try {
            $this->sizes->generate($row);
        } catch (ConversionFailed $failed) {
            $this->sizes->markFailed($row, $failed->reason);

            return "its sizes could not be made ({$failed->reason})";
        } catch (Throwable $exception) {
            report($exception);

            return 'its sizes could not be made';
        }

        return null;
    }

    /**
     * Moves the piece's version on without touching anything else of it
     * (as App\Actions\Photos\PhotoOwnerChange does): no model events, and
     * no `last_save_id`, which only a save in the studio sets.
     */
    private function moveVersion(Artwork $artwork): void
    {
        Artwork::withTrashed()->whereKey($artwork->id)->update([
            'lock_version' => DB::raw('`lock_version` + 1'),
            'updated_at' => now(),
        ]);
    }

    /** The activity log's line: the piece's number, and no text of it. */
    public static function logLine(PackagePiece|string $piece): string
    {
        return (is_string($piece) ? $piece : $piece->number).', from Atelier Catalog';
    }

    /**
     * @param  list<string>  $numbers
     */
    private static function some(array $numbers): string
    {
        $numbers = array_values(array_unique($numbers));

        return implode(', ', array_slice($numbers, 0, 5)).(count($numbers) > 5 ? ' and '.(count($numbers) - 5).' more' : '');
    }
}
