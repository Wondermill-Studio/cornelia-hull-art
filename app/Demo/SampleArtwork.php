<?php

namespace App\Demo;

use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Enums\SalesMethod;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Models\Subject;
use App\Photos\PhotoSizes;
use App\Photos\SourceStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The sample pieces of `php artisan demo:artwork` (Phase 4 plan, section 5):
 * invented titles and plain painted shapes, so the public pages can be seen
 * and tested with something in them. Never part of `db:seed`, never in
 * production.
 *
 * Every sample is marked: its `source_ref`, and each of its photographs',
 * starts with `demo:`. That mark is the only thing removal looks at.
 *
 * The photographs go through the real storage and conversion code: the
 * source is kept by SourceStore, the sizes are made by PhotoSizes, and the
 * public copies are put up and taken down by PhotoPublisher as each piece
 * is published, hidden or trashed. Sizes are made at once rather than on
 * the queue, so the pieces are complete when the command ends.
 *
 * Running it again brings the samples back to their intended state (a
 * sample moved to the trash by `--remove` is restored) and adds only those
 * that are missing; it never makes a second copy.
 *
 * Removal moves the samples to the trash, the same way the studio does, and
 * deletes nothing: the rule that nothing is deleted for good (D-064) has no
 * exception for samples, and the source files cannot be deleted at all
 * (SourceStore has no way to, D-125). Trashed samples are off the site and
 * their public copies withdrawn; they stay visible in the studio's trash.
 */
final class SampleArtwork
{
    public const MARK = 'demo:';

    /** The number of hand-made samples; `--count` beyond it adds simple ones. */
    public const DEFINED = 24;

    public function __construct(
        private readonly SourceStore $sources,
        private readonly PhotoSizes $sizes,
        private readonly SamplePainter $painter,
    ) {}

    /**
     * Makes or restores the first `$count` samples.
     *
     * @return array{created: int, restored: int, total: int}
     */
    public function load(int $count = self::DEFINED): array
    {
        $collections = Category::withTrashed()->pluck('id', 'slug');
        $subjects = Subject::query()->pluck('id', 'slug');

        if ($collections->count() < 3 || $subjects->isEmpty()) {
            throw new RuntimeException('The collections and subjects are missing. Run `php artisan db:seed` first.');
        }

        $created = 0;
        $restored = 0;

        foreach (array_slice(self::definitions($count), 0, $count) as $index => $sample) {
            $outcome = $this->ensure($index, $sample, $collections, $subjects);
            $created += $outcome === 'created' ? 1 : 0;
            $restored += $outcome === 'restored' ? 1 : 0;
        }

        return ['created' => $created, 'restored' => $restored, 'total' => $count];
    }

    /**
     * One more piece on the site, made the same way as a sample (a painted
     * photograph through the real storage and conversion), but not one of
     * the samples: its mark is the caller's own, so load() and remove()
     * never touch it. For the browser tests of the shop, where every test
     * buys a piece of its own.
     *
     * @param  array<string, mixed>  $sample  As in definitions(): title, collection, availability, price, prints, photos.
     */
    public function extra(string $reference, array $sample): Artwork
    {
        if (str_starts_with($reference, self::MARK)) {
            throw new RuntimeException('An extra piece cannot carry the mark of the samples.');
        }

        $piece = $this->create($reference, $sample, Category::withTrashed()->pluck('id', 'slug'), Subject::query()->pluck('id', 'slug'));
        $piece->publish();

        return $piece->refresh();
    }

    /**
     * Moves every sample that is not already there to the trash, and
     * nothing else. Returns how many were moved.
     */
    public function remove(): int
    {
        $moved = 0;

        foreach (self::query()->get() as $piece) {
            // Checked again on each row: only samples are touched.
            if (! str_starts_with((string) $piece->source_ref, self::MARK)) {
                continue;
            }

            $piece->delete();
            $moved++;
        }

        return $moved;
    }

    /**
     * Samples, by their mark, not in the trash.
     *
     * @return Builder<Artwork>
     */
    public static function query(): Builder
    {
        return Artwork::query()->where('source_ref', 'like', self::MARK.'%');
    }

    public static function reference(int $index): string
    {
        return self::MARK.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * @param  Collection<string, int>  $collections
     * @param  Collection<string, int>  $subjects
     * @param  array<string, mixed>  $sample
     * @return 'created'|'restored'|'kept'
     */
    private function ensure(int $index, array $sample, Collection $collections, Collection $subjects): string
    {
        $reference = self::reference($index);
        $piece = Artwork::withTrashed()->where('source_ref', $reference)->first();
        $outcome = 'kept';

        if ($piece === null) {
            $piece = $this->create($reference, $sample, $collections, $subjects);
            $outcome = 'created';
        } elseif ($piece->trashed() && $sample['state'] !== 'trashed') {
            $piece->restore();
            $outcome = 'restored';
        }

        $this->bringToState($piece, $sample);

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $sample
     * @param  Collection<string, int>  $collections
     * @param  Collection<string, int>  $subjects
     */
    private function create(string $reference, array $sample, Collection $collections, Collection $subjects): Artwork
    {
        /** @var Artwork $piece */
        $piece = DB::transaction(function () use ($reference, $sample, $collections, $subjects): Artwork {
            $piece = new Artwork;
            $piece->fill([
                'category_id' => $collections[$sample['collection']],
                'title' => $sample['title'],
                'summary' => $sample['summary'] ?? null,
                'description' => $sample['description'] ?? null,
                'availability' => $sample['availability'] ?? Availability::NotForSale,
                // The samples with a price are offered at it; said outright,
                // since a new piece otherwise starts as shown only.
                'sales_method' => SalesMethod::FixedPrice,
                'price_cents' => $sample['price'] ?? null,
                'year' => $sample['year'] ?? null,
                'medium' => $sample['medium'] ?? null,
                'support' => $sample['support'] ?? null,
                'dimensions' => $sample['dimensions'] ?? null,
                'is_featured' => $sample['featured'] ?? false,
                'private_note' => 'A sample made by `php artisan demo:artwork`. Not a real piece.',
            ]);
            $piece->forceFill(['source_ref' => $reference])->save();

            /** @var list<string> $tags */
            $tags = $sample['subjects'] ?? [];
            $piece->subjects()->sync(array_values(array_filter(array_map(fn (string $slug) => $subjects[$slug] ?? null, $tags))));

            /** @var list<array{0: string, 1: int, 2?: int|null, 3?: bool}> $prints */
            $prints = $sample['prints'] ?? [];

            foreach ($prints as $order => $print) {
                PrintOption::query()->create([
                    'artwork_id' => $piece->id,
                    'label' => $print[0],
                    'price_cents' => $print[1],
                    'stock' => $print[2] ?? null,
                    'is_active' => $print[3] ?? true,
                    'sort_order' => $order,
                ]);
            }

            return $piece;
        });

        /** @var list<array{0: string|null, 1: int, 2: int, 3?: string, 4?: string}> $photos */
        $photos = $sample['photos'];

        foreach ($photos as $position => $photo) {
            $this->addPhoto($piece, $reference.'-'.($position + 1), $position, $photo[0], $photo[1], $photo[2], $photo[3] ?? 'jpeg', caption: $photo[4] ?? null);
        }

        // Its two sides for "Turn it over", as she would choose them.
        FacesFromLabels::apply($piece);

        // A photograph she removed: in the trash, never on the site.
        if ($sample['removedPhoto'] ?? false) {
            $this->addPhoto($piece, $reference.'-removed', count($photos), 'Removed view', 900, 700, 'jpeg')->delete();
        }

        return $piece;
    }

    /**
     * @param  array<string, mixed>  $sample
     */
    private function bringToState(Artwork $piece, array $sample): void
    {
        $state = $sample['state'];
        $publishedAt = CarbonImmutable::now()->subDays((int) ($sample['age'] ?? 1));

        if ($state !== 'draft' && $piece->status === ListingStatus::Draft && ! $piece->trashed()) {
            $piece->publish($publishedAt);
        }

        match ($state) {
            'published' => $piece->status !== ListingStatus::Published ? $piece->publish($publishedAt) : null,
            'draft' => $piece->status !== ListingStatus::Draft ? $piece->unpublish() : null,
            'archived' => $piece->status !== ListingStatus::Archived ? $piece->archive() : null,
            'trashed' => $piece->trashed() ? null : $piece->delete(),
            default => throw new RuntimeException("Unknown sample state [{$state}]."),
        };

        // A photograph added after it went on the site, waiting for her
        // Save: staged, never public (D-082).
        if (($sample['stagedPhoto'] ?? false) && $piece->status === ListingStatus::Published && ! $piece->trashed()
            && ! Photograph::query()->where('artwork_id', $piece->id)->where('state', PhotoState::Staged)->exists()) {
            $position = (int) Photograph::withTrashed()->where('artwork_id', $piece->id)->max('position') + 1;
            $this->addPhoto($piece, $piece->source_ref.'-staged', $position, 'Staged view', 1000, 800, 'jpeg', PhotoState::Staged);
        }
    }

    private function addPhoto(
        Artwork $piece,
        string $reference,
        int $position,
        ?string $label,
        int $width,
        int $height,
        string $format,
        PhotoState $state = PhotoState::Live,
        ?string $caption = null,
    ): Photograph {
        $format = $format === 'png' ? 'png' : 'jpeg';
        $file = $this->painter->paint($reference, $width, $height, $format);

        try {
            $checksum = (string) hash_file('sha256', $file);
            $extension = $format === 'png' ? 'png' : 'jpg';
            $sourcePath = $this->sources->add($file, $extension, $checksum);
            $name = strtolower(str_replace(':', '-', $reference)).'.'.$extension;

            $photo = new Photograph;
            $photo->forceFill([
                'artwork_id' => $piece->id,
                'state' => $state,
                'position' => $position,
                'label' => $label,
                'caption' => $caption,
                'alt_text' => 'Sample picture of painted shapes, standing in for '.$piece->title.($label !== null ? ', '.mb_strtolower($label) : ''),
                'source_path' => $sourcePath,
                'original_name' => $name,
                'mime_type' => $format === 'png' ? 'image/png' : 'image/jpeg',
                'byte_size' => (int) filesize($file),
                'checksum_sha256' => $checksum,
                'width' => $width,
                'height' => $height,
                'source_ref' => $reference,
            ])->save();
        } finally {
            @unlink($file);
        }

        // At once, through the same code as the queued job.
        $this->sizes->generate($photo);

        return $photo->refresh();
    }

    /**
     * The samples. Collections: stones, painted-objects,
     * paintings-and-drawings. Subjects: landscapes, wildlife,
     * animals-and-pets, whimsy. Photos: [label, width, height, format,
     * caption]: the label is the studio's working word, never shown on the
     * site; only two samples have a caption, which is (D-241).
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(int $count = self::DEFINED): array
    {
        $p = fn (string $text) => '<p>'.$text.'</p>';

        $samples = [
            ['title' => 'Heron at First Light', 'collection' => 'stones', 'subjects' => ['wildlife', 'landscapes'], 'state' => 'published', 'featured' => true, 'age' => 2,
                'summary' => 'A grey heron waits in the shallows as the mist lifts.',
                'description' => $p('A sample piece. The shapes stand in for a heron on a smooth river stone.').$p('Turn it over for the reeds on the back.'),
                'availability' => Availability::Available, 'price' => 14500, 'year' => '2025', 'medium' => 'Acrylic', 'support' => 'River stone', 'dimensions' => '9 × 7 cm',
                'photos' => [['Front', 2400, 1600], ['Reverse', 2200, 1650, 'jpeg', 'The reeds on the back'], ['Detail', 1500, 1500]],
                'prints' => [['A4 giclée print', 4500], ['A3 giclée print', 6500, 0], ['Old poster', 2000, null, false]]],
            ['title' => 'Moose in the Morning Fog', 'collection' => 'paintings-and-drawings', 'subjects' => ['wildlife'], 'state' => 'published', 'featured' => true, 'age' => 3,
                'summary' => 'A sample painting: a tall shape in a pale field.',
                'availability' => Availability::Sold, 'price' => 52000, 'year' => '2024', 'medium' => 'Oil', 'support' => 'Canvas', 'dimensions' => '60 × 80 cm',
                'photos' => [['Front', 1500, 2100], ['In a room', 2400, 1600]]],
            ['title' => 'Three Pebbles, One Tide', 'collection' => 'stones', 'subjects' => ['landscapes'], 'state' => 'published', 'featured' => true, 'age' => 4,
                'availability' => Availability::NotForSale,
                'photos' => [['Front', 3200, 800]]],
            ['title' => 'Sleeping Fox', 'collection' => 'stones', 'subjects' => ['wildlife', 'animals-and-pets'], 'state' => 'published', 'age' => 5,
                'summary' => 'Curled up on a round stone.',
                'availability' => Availability::Available, 'price' => 9500, 'medium' => 'Acrylic', 'support' => 'Beach stone',
                'photos' => [['Front', 1800, 1800], ['Reverse', 1800, 1700]], 'stagedPhoto' => true],
            ['title' => 'Lighthouse Path', 'collection' => 'paintings-and-drawings', 'subjects' => ['landscapes'], 'state' => 'published', 'age' => 6,
                'availability' => Availability::Available, 'price' => 32000, 'year' => '2023', 'medium' => 'Watercolour', 'support' => 'Paper', 'dimensions' => '30 × 40 cm',
                'photos' => [['Front', 2400, 1700]], 'removedPhoto' => true],
            ['title' => 'Tall Birch Stone', 'collection' => 'stones', 'subjects' => ['landscapes'], 'state' => 'published', 'age' => 7,
                'availability' => Availability::NotForSale, 'support' => 'Standing stone',
                'photos' => [['Front', 700, 2600], ['Side', 800, 2400]]],
            ['title' => 'Tiny Ladybird', 'collection' => 'stones', 'subjects' => ['whimsy', 'wildlife'], 'state' => 'published', 'age' => 8,
                'summary' => 'The smallest sample: its photograph is only 240 pixels wide and is never enlarged.',
                'availability' => Availability::Available, 'price' => 2500,
                'photos' => [['Front', 240, 180, 'png']]],
            ['title' => 'Painted Ostrich Egg', 'collection' => 'painted-objects', 'subjects' => ['wildlife'], 'state' => 'published', 'age' => 9,
                'availability' => Availability::Available, 'price' => 68000, 'medium' => 'Acrylic', 'support' => 'Ostrich egg', 'dimensions' => '15 cm tall',
                'photos' => [['Front', 1400, 1900], ['Reverse', 1400, 1900], ['Top', 1600, 1600], ['Detail', 2000, 1400, 'jpeg', 'A closer look at the feathers']],
                'prints' => [['Small print', 3500], ['Large print', 7500]]],
            ['title' => 'Sand Dollar Sea', 'collection' => 'painted-objects', 'subjects' => ['landscapes'], 'state' => 'published', 'age' => 10,
                'availability' => Availability::Sold, 'price' => 8000, 'support' => 'Sand dollar',
                'photos' => [['Front', 1600, 1600]]],
            ['title' => 'Kitten under the Moon', 'collection' => 'stones', 'subjects' => ['animals-and-pets'], 'state' => 'published', 'age' => 11,
                'availability' => Availability::Available, 'price' => 11000, 'year' => '2025',
                'photos' => [['Front', 1600, 2000], ['Reverse', 1600, 1900]]],
            ['title' => 'Whale Song', 'collection' => 'paintings-and-drawings', 'subjects' => ['whimsy'], 'state' => 'published', 'age' => 12,
                'availability' => Availability::NotForSale, 'medium' => 'Ink', 'support' => 'Paper',
                'photos' => [['Front', 2600, 1100]]],
            ['title' => 'Garden Gnome Teapot', 'collection' => 'painted-objects', 'subjects' => ['whimsy'], 'state' => 'published', 'age' => 13,
                'availability' => Availability::Available, 'price' => 4200,
                'photos' => [[null, 1500, 1500], [null, 1500, 1200]]],
            ['title' => 'Owl at Dusk', 'collection' => 'stones', 'subjects' => ['wildlife'], 'state' => 'published', 'age' => 14,
                'availability' => Availability::Sold, 'price' => 12500, 'medium' => 'Acrylic',
                'photos' => [['Front', 1700, 2100]]],
            ['title' => 'Mountain Lake Panorama', 'collection' => 'paintings-and-drawings', 'subjects' => ['landscapes'], 'state' => 'published', 'age' => 15,
                'availability' => Availability::Available, 'price' => 89000, 'year' => '2022', 'medium' => 'Oil', 'support' => 'Board', 'dimensions' => '30 × 120 cm',
                'photos' => [['Front', 3200, 900], ['Detail', 1600, 1200]]],
            ['title' => 'Puppy with a Ball', 'collection' => 'stones', 'subjects' => ['animals-and-pets', 'whimsy'], 'state' => 'published', 'age' => 16,
                'availability' => Availability::Available, 'price' => 9000,
                'photos' => [['Front', 1900, 1500], ['Reverse', 1900, 1500]]],
            ['title' => 'Bluebird Spoon', 'collection' => 'painted-objects', 'subjects' => ['wildlife'], 'state' => 'published', 'age' => 17,
                'availability' => Availability::NotForSale, 'support' => 'Wooden spoon',
                'photos' => [['Front', 600, 2200]]],
            ['title' => 'Harbour Boats', 'collection' => 'paintings-and-drawings', 'subjects' => ['landscapes'], 'state' => 'published', 'age' => 18,
                'availability' => Availability::Available, 'price' => 27500, 'medium' => 'Watercolour',
                'photos' => [['Front', 2100, 1500]]],
            ['title' => 'Snail Racing Club', 'collection' => 'stones', 'subjects' => ['whimsy'], 'state' => 'published', 'age' => 19,
                'availability' => Availability::Available, 'price' => 6500,
                'photos' => [['Front', 1500, 1100], ['Reverse', 1500, 1100], ['Detail', 900, 900]]],
            ['title' => 'Field of Poppies', 'collection' => 'paintings-and-drawings', 'subjects' => ['landscapes'], 'state' => 'published', 'age' => 20,
                'availability' => Availability::Sold, 'price' => 41000,
                'photos' => [['Front', 1800, 1350]]],
            ['title' => 'Draft Otter', 'collection' => 'stones', 'subjects' => ['wildlife'], 'state' => 'draft',
                'availability' => Availability::Available, 'price' => 9900,
                'photos' => [['Front', 1600, 1200]]],
            ['title' => 'Unfinished Barn', 'collection' => 'paintings-and-drawings', 'subjects' => ['landscapes'], 'state' => 'draft',
                'photos' => [['Front', 2000, 1400]]],
            ['title' => 'Hidden Hedgehog', 'collection' => 'stones', 'subjects' => ['wildlife'], 'state' => 'archived', 'age' => 30,
                'availability' => Availability::Sold, 'price' => 8800,
                'photos' => [['Front', 1500, 1500], ['Reverse', 1500, 1400]]],
            ['title' => 'Trashed Teacup', 'collection' => 'painted-objects', 'subjects' => ['whimsy'], 'state' => 'trashed', 'age' => 40,
                'availability' => Availability::NotForSale,
                'photos' => [['Front', 1400, 1400]]],
            ['title' => 'Robin on a Fence Post', 'collection' => 'stones', 'subjects' => ['wildlife'], 'state' => 'published', 'age' => 21,
                'availability' => Availability::Available, 'price' => 7500,
                'photos' => [['Front', 1300, 1700]]],
        ];

        // Simple extra samples beyond the hand-made ones, for a large gallery.
        $kinds = ['stones', 'stones', 'stones', 'painted-objects', 'paintings-and-drawings'];
        $tags = ['landscapes', 'wildlife', 'animals-and-pets', 'whimsy'];
        $shapes = [[1200, 900], [900, 1200], [1000, 1000], [1400, 700], [700, 1300]];

        for ($i = count($samples); $i < $count; $i++) {
            $samples[] = [
                'title' => 'Sample Piece '.($i + 1),
                'collection' => $kinds[$i % count($kinds)],
                'subjects' => [$tags[$i % count($tags)]],
                'state' => 'published',
                'age' => 22 + $i,
                'availability' => Availability::NotForSale,
                'photos' => [['Front', ...$shapes[$i % count($shapes)]]],
            ];
        }

        return $samples;
    }
}
