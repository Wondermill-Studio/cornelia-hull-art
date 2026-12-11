<?php

namespace Tests\Support\Site;

use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Models\Subject;
use Database\Seeders\CategorySeeder;
use Database\Seeders\PageSeeder;
use Database\Seeders\SubjectSeeder;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pieces with photograph rows whose sizes are recorded as made (no files:
 * the public pages only need the rows and PhotoPublisher's addresses). The
 * photo disks are faked, so publishing never touches real storage.
 *
 * @mixin TestCase
 */
trait MakesPublicPieces
{
    protected function setUpCatalog(): void
    {
        foreach (['originals', 'derivatives', 'public', 'temp'] as $disk) {
            Storage::fake((string) config("photos.disks.{$disk}"));
        }

        $this->seed([CategorySeeder::class, SubjectSeeder::class, PageSeeder::class]);
    }

    protected function collection(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->firstOrFail();
    }

    protected function subject(string $slug): Subject
    {
        return Subject::query()->where('slug', $slug)->firstOrFail();
    }

    /**
     * A photograph row of a piece with its three sizes recorded, fitted
     * inside 480, 1200 and 2400 pixels and never enlarged.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function photoOf(Artwork $piece, int $width = 3000, int $height = 2000, array $attributes = []): Photograph
    {
        $sizes = [];

        foreach (['thumbnail' => 480, 'gallery' => 1200, 'full' => 2400] as $name => $bound) {
            $scale = min(1, $bound / max($width, $height));
            $sizes[$name] = ['width' => max(1, (int) round($width * $scale)), 'height' => max(1, (int) round($height * $scale)), 'bytes' => 1000];
        }

        return Photograph::factory()->ready()->create([
            'artwork_id' => $piece->id,
            'width' => $width,
            'height' => $height,
            'sizes' => $sizes,
            'label' => 'Front',
            'position' => (int) Photograph::withTrashed()->where('artwork_id', $piece->id)->max('position') + 1,
            ...$attributes,
        ]);
    }

    /**
     * Her working labels of the photographs these public pictures are of,
     * in order. A label is never sent to a public page (D-241), so each is
     * found on the server by the folder in its picture's address.
     *
     * @param  iterable<array-key, array<string, mixed>>  $images  public pictures: each has `src`
     * @return list<string|null>
     */
    protected function labelsOf(iterable $images): array
    {
        $labels = [];

        foreach ($images as $image) {
            preg_match('#/photos/([^/]+)/#', (string) parse_url((string) $image['src'], PHP_URL_PATH), $found);
            $label = Photograph::withTrashed()->where('public_token', $found[1] ?? '')->value('label');
            $labels[] = is_string($label) ? $label : null;
        }

        return $labels;
    }

    /**
     * A piece on the site with one ready photograph (or the ones given).
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $subjects
     */
    protected function publicPiece(array $attributes = [], string $collection = 'stones', array $subjects = [], int $photos = 1): Artwork
    {
        $piece = Artwork::factory()->create(['category_id' => $this->collection($collection)->id, ...$attributes]);
        $piece->subjects()->sync(array_map(fn (string $slug) => $this->subject($slug)->id, $subjects));

        for ($i = 0; $i < $photos; $i++) {
            $this->photoOf($piece, attributes: ['label' => $i === 0 ? 'Front' : 'View '.($i + 1)]);
        }

        // Each later piece first published a minute later than the one before.
        $piece->publish(now()->subDays(100)->addMinutes(Artwork::query()->count()));

        return $piece->refresh();
    }
}
