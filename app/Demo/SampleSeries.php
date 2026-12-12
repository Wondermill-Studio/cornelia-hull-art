<?php

namespace App\Demo;

use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Enums\SeriesOrderMode;
use App\Models\Photograph;
use App\Models\Series;
use App\Models\SeriesStyle;
use App\Photos\PhotoPublisher;
use App\Photos\PhotoSizes;
use App\Photos\SourceStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The sample made-to-order series of `php artisan demo:series` (Phase 5,
 * work package 6): invented series with styles and plain painted shapes
 * for photographs, so the made-to-order pages can be seen and tried with
 * something in them. Never part of `db:seed`, never in production.
 *
 * Separate from `demo:catalog`, on purpose: that command reads Cornelia's
 * real archive, needs it mounted, and makes only what the archive holds.
 * These are synthetic, like `demo:artwork`'s pieces, and need nothing.
 *
 * Every sample is marked: its `source_ref`, and each of its photographs',
 * starts with `demo:series:`. That mark is the only thing this class
 * looks at: a series made by hand in the studio is never touched.
 *
 * Running it again restores a sample from the trash and adds only those
 * that are missing; it never makes a second copy and never changes a
 * sample that exists (so what was edited in the studio stays edited).
 * Removal moves the samples to the trash and deletes nothing (D-064).
 */
final class SampleSeries
{
    public const MARK = 'demo:series:';

    public function __construct(
        private readonly SourceStore $sources,
        private readonly PhotoSizes $sizes,
        private readonly SamplePainter $painter,
        private readonly PhotoPublisher $publisher,
    ) {}

    /**
     * @return array{created: int, restored: int, total: int}
     */
    public function load(): array
    {
        $created = 0;
        $restored = 0;

        foreach (self::definitions() as $key => $sample) {
            $reference = self::MARK.$key;
            $series = Series::withTrashed()->where('source_ref', $reference)->first();

            if ($series === null) {
                $series = $this->create($reference, $sample);
                $created++;
            } elseif ($series->trashed()) {
                $series->restore();
                $restored++;
            }

            $this->publisher->syncOwner($series);
        }

        return ['created' => $created, 'restored' => $restored, 'total' => self::query()->count()];
    }

    /** Moves every sample series to the trash, and nothing else. */
    public function remove(): int
    {
        $moved = 0;

        foreach (self::query()->get() as $series) {
            // Checked again on each row: only samples are touched.
            if (! str_starts_with((string) $series->source_ref, self::MARK)) {
                continue;
            }

            $series->delete();
            $moved++;
        }

        return $moved;
    }

    /**
     * One more series made the same way, under a reference of the
     * caller's own that does not start with the mark: load() and remove()
     * never see it. For the browser tests, which each make their own.
     *
     * @param  array<string, mixed>  $sample  as one of definitions()
     */
    public function extra(string $reference, array $sample): Series
    {
        if (str_starts_with($reference, self::MARK)) {
            throw new InvalidArgumentException('An extra series needs a reference of its own.');
        }

        $series = $this->create($reference, $sample);
        $this->publisher->syncOwner($series);

        return $series->refresh();
    }

    /**
     * Samples, by their mark, not in the trash.
     *
     * @return Builder<Series>
     */
    public static function query(): Builder
    {
        return Series::query()->where('source_ref', 'like', self::MARK.'%');
    }

    /**
     * @param  array<string, mixed>  $sample
     */
    private function create(string $reference, array $sample): Series
    {
        $series = DB::transaction(function () use ($reference, $sample): Series {
            $series = new Series([
                'title' => $sample['title'],
                'summary' => $sample['summary'],
                'description' => $sample['description'],
                'order_mode' => $sample['mode'],
                'base_price_cents' => $sample['price'],
                'lead_time' => $sample['lead_time'],
                'accepts_notes' => $sample['notes'],
                'note_prompt' => $sample['prompt'] ?? null,
                'sort_order' => (int) Series::withTrashed()->max('sort_order') + 1,
            ]);
            $series->forceFill(['source_ref' => $reference])->save();

            $styles = [];

            foreach ($sample['styles'] as $position => [$label, $adds]) {
                $styles[$label] = SeriesStyle::query()->create([
                    'series_id' => $series->id,
                    'label' => $label,
                    'price_adjustment_cents' => $adds,
                    'sort_order' => $position,
                ]);
            }

            foreach ($sample['photos'] as $position => $listed) {
                // The label is the studio's working word; the caption, when
                // a sample has one, is what the site shows (D-241).
                [$label, $width, $height, $shows] = $listed;
                $photo = $this->addPhoto($series, $reference.':'.($position + 1), $position, $label, $width, $height, $listed[4] ?? null);

                foreach ($shows as $style) {
                    DB::table('photograph_series_style')->insert([
                        'series_style_id' => $styles[$style]->id,
                        'photograph_id' => $photo->id,
                        'position' => $position,
                    ]);
                }
            }

            return $series;
        });

        if ($series->status !== ListingStatus::Published) {
            $series->publish();
        }

        return $series;
    }

    private function addPhoto(Series $series, string $reference, int $position, string $label, int $width, int $height, ?string $caption = null): Photograph
    {
        $file = $this->painter->paint($reference, $width, $height, 'jpeg');

        try {
            $checksum = (string) hash_file('sha256', $file);
            $sourcePath = $this->sources->add($file, 'jpg', $checksum);

            $photo = new Photograph;
            $photo->forceFill([
                'series_id' => $series->id,
                'state' => PhotoState::Live,
                'position' => $position,
                'label' => $label,
                'caption' => $caption,
                'alt_text' => 'Sample picture of painted shapes, standing in for '.$series->title.', '.mb_strtolower($caption ?? $label),
                'source_path' => $sourcePath,
                'original_name' => strtolower(str_replace(':', '-', $reference)).'.jpg',
                'mime_type' => 'image/jpeg',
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
     * The samples. Styles: [name, what it adds in cents]. Photos: [label,
     * width, height, the styles it shows].
     *
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            'felted-animals' => [
                'title' => 'Sample felted farm animals',
                'summary' => 'A sample series: small felted animals, each made by hand when it is ordered.',
                'description' => '<p>This is a sample series, made by <code>demo:series</code> so the made-to-order pages have something in them. Each animal is needle-felted from wool and stands about as tall as a hand.</p><p>Choose a style to see its photographs first.</p>',
                'mode' => SeriesOrderMode::Direct,
                'price' => 8500,
                'lead_time' => 'Making one takes about three weeks.',
                'notes' => true,
                'prompt' => 'Would you like a particular colour, or a name on its tag? (optional)',
                'styles' => [['Pig', 0], ['Sheep', 0], ['Highland cow', 1500]],
                'photos' => [
                    ['The three together', 1600, 1200, ['Pig', 'Sheep', 'Highland cow']],
                    ['Pig', 1200, 1200, ['Pig']],
                    ['Pig, from the side', 1400, 1000, ['Pig']],
                    ['Sheep', 1000, 1300, ['Sheep']],
                    ['Highland cow', 1500, 1100, ['Highland cow']],
                    ['In the hand, for size', 1200, 900, []],
                ],
            ],
            'pet-portrait-stones' => [
                'title' => 'Sample pet portrait stones',
                'summary' => 'A sample series that is asked for first: a portrait of your pet on a beach stone.',
                'description' => '<p>This is a sample series, made by <code>demo:series</code>. It is one Cornelia agrees with each buyer before anything is paid, so its page has a way to ask and no “Add to cart”.</p>',
                'mode' => SeriesOrderMode::ApprovedFirst,
                'price' => 12000,
                'lead_time' => 'Usually four to six weeks from when we agree.',
                'notes' => true,
                'styles' => [['Small stone', 0], ['Large stone', 6000]],
                'photos' => [
                    ['A finished portrait', 1300, 1300, ['Small stone', 'Large stone']],
                    ['Small stone', 1200, 1000, ['Small stone']],
                    ['Large stone', 1600, 1100, ['Large stone']],
                ],
            ],
            'painted-ornaments' => [
                'title' => 'Sample painted ornaments',
                'summary' => 'A sample series without styles: one ornament, painted to order.',
                'description' => '<p>This is a sample series, made by <code>demo:series</code>. It has no styles and takes no note, to show the simplest case.</p>',
                'mode' => SeriesOrderMode::Direct,
                'price' => 3200,
                'lead_time' => null,
                'notes' => false,
                'styles' => [],
                'photos' => [
                    ['Front', 1100, 1400, []],
                    ['Reverse', 1100, 1400, []],
                ],
            ],
        ];
    }
}
