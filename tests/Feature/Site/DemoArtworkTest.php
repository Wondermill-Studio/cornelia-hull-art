<?php

namespace Tests\Feature\Site;

use App\Demo\SampleArtwork;
use App\Enums\ListingStatus;
use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `php artisan demo:artwork` (Phase 4 plan, section 5). Most tests load the
 * first three samples only: each photograph is really converted, which
 * takes time. The browser tests load the whole set.
 */
class DemoArtworkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['originals', 'derivatives', 'public', 'temp'] as $disk) {
            Storage::fake((string) config("photos.disks.{$disk}"));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherEnvironments(): array
    {
        return [
            'production' => ['production'],
            'staging' => ['staging'],
            'prod' => ['prod'],
            'capitalised' => ['Production'],
            'local, misspelt' => ['locale'],
            'empty' => [''],
        ];
    }

    /**
     * Only a development or test copy may have samples: an allowlist
     * written in the command, so no name it does not know lets it run.
     */
    #[DataProvider('otherEnvironments')]
    public function test_it_refuses_to_run_anywhere_but_a_development_or_test_copy(string $environment): void
    {
        $this->seed([CategorySeeder::class, SubjectSeeder::class]);
        $this->app->detectEnvironment(fn () => $environment);

        $this->artisan('demo:artwork', ['--count' => 1])
            ->expectsOutputToContain('runs only on a development or test copy')
            ->assertFailed();
        $this->artisan('demo:artwork', ['--remove' => true])
            ->expectsOutputToContain('runs only on a development or test copy')
            ->assertFailed();

        $this->assertSame(0, Artwork::withTrashed()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedEnvironments(): array
    {
        return ['local' => ['local'], 'testing' => ['testing'], 'e2e' => ['e2e']];
    }

    #[DataProvider('allowedEnvironments')]
    public function test_it_runs_on_a_development_or_test_copy(string $environment): void
    {
        $this->app->detectEnvironment(fn () => $environment);

        // Nothing to remove, but past the check.
        $this->artisan('demo:artwork', ['--remove' => true])
            ->expectsOutputToContain('Moved 0 sample pieces to the trash')
            ->assertSuccessful();
    }

    public function test_it_is_not_part_of_the_seeders(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Artwork::withTrashed()->count());
        $this->assertSame(0, Photograph::withTrashed()->count());
    }

    public function test_it_needs_the_collections_and_subjects(): void
    {
        $this->artisan('demo:artwork', ['--count' => 1])
            ->expectsOutputToContain('db:seed')
            ->assertFailed();
    }

    public function test_it_rejects_a_count_out_of_range(): void
    {
        $this->artisan('demo:artwork', ['--count' => 0])->assertExitCode(2);
        $this->artisan('demo:artwork', ['--count' => 'many'])->assertExitCode(2);
    }

    public function test_samples_are_made_through_the_real_photo_code_and_put_on_the_site(): void
    {
        $this->seed([CategorySeeder::class, SubjectSeeder::class]);

        $this->artisan('demo:artwork', ['--count' => 3])
            ->expectsOutputToContain('Samples ready: 3 (3 made, 0 back from the trash)')
            ->assertSuccessful();

        $pieces = SampleArtwork::query()->orderBy('source_ref')->get();
        $this->assertSame(['demo:001', 'demo:002', 'demo:003'], $pieces->pluck('source_ref')->all());
        $this->assertTrue($pieces->every(fn (Artwork $piece) => $piece->status === ListingStatus::Published));

        $publisher = app(PhotoPublisher::class);
        $originals = Storage::disk((string) config('photos.disks.originals'));
        $photos = Photograph::query()->whereIn('artwork_id', $pieces->modelKeys())->get();

        // Three, two and one photographs.
        $this->assertCount(6, $photos);

        foreach ($photos as $photo) {
            $this->assertStringStartsWith('demo:', (string) $photo->source_ref);
            $this->assertSame(SizesState::Ready, $photo->sizes_state);
            $this->assertTrue($originals->exists($photo->source_path), 'The source is kept.');
            $this->assertTrue($publisher->disk()->exists($publisher->publicPath($photo->public_token, 'full')), 'The public copy is there.');
            $this->assertNull($photo->uploaded_by);
        }

        $this->assertSame(['Front', 'Reverse', 'Detail'], $photos->where('artwork_id', $pieces[0]->id)->sortBy('position')->pluck('label')->values()->all());

        $this->get('/artwork/heron-at-first-light')->assertOk();
        $this->get('/gallery')->assertInertia(fn ($page) => $page->where('pagination.total', 3));
    }

    public function test_removal_moves_only_the_samples_to_the_trash_and_deletes_nothing(): void
    {
        $this->seed([CategorySeeder::class, SubjectSeeder::class]);

        // Her own pieces: one from the old catalogue, one made in the studio.
        $hers = Artwork::factory()->published()->create(['category_id' => Category::query()->value('id')]);
        $hers->forceFill(['source_ref' => 'catalog:demo:1'])->saveQuietly();
        $studio = Artwork::factory()->published()->create(['category_id' => Category::query()->value('id')]);

        $this->artisan('demo:artwork', ['--count' => 2])->assertSuccessful();

        $photos = Photograph::query()->whereIn('artwork_id', SampleArtwork::query()->pluck('id'))->get();
        $sources = $photos->pluck('source_path')->all();
        $publisher = app(PhotoPublisher::class);
        $originals = Storage::disk((string) config('photos.disks.originals'));

        $this->artisan('demo:artwork', ['--remove' => true])
            ->expectsOutputToContain('Moved 2 sample pieces to the trash')
            ->assertSuccessful();

        $this->assertSame(0, SampleArtwork::query()->count());
        $this->assertSame(2, SampleArtwork::query()->onlyTrashed()->count(), 'Trashed, not deleted.');
        $this->assertFalse($hers->refresh()->trashed());
        $this->assertFalse($studio->refresh()->trashed());
        $this->assertSame($photos->count(), Photograph::withTrashed()->whereIn('id', $photos->modelKeys())->count(), 'No photograph row is deleted.');

        foreach ($sources as $source) {
            $this->assertTrue($originals->exists($source), 'No source file is deleted.');
        }

        foreach ($photos as $photo) {
            $this->assertFalse($publisher->disk()->exists($publisher->publicPath($photo->public_token, 'full')), 'The public copies are withdrawn.');
        }

        $this->get('/artwork/heron-at-first-light')->assertNotFound();

        // Running it again brings them back, without making copies.
        $this->artisan('demo:artwork', ['--count' => 2])
            ->expectsOutputToContain('(0 made, 2 back from the trash)')
            ->assertSuccessful();

        $this->assertSame(2, SampleArtwork::query()->count());
        $this->assertSame(2, Artwork::withTrashed()->where('source_ref', 'like', 'demo:%')->count());
        $this->assertSame($photos->count(), Photograph::withTrashed()->whereIn('artwork_id', SampleArtwork::query()->pluck('id'))->where('source_ref', 'not like', '%-staged')->count());
        $this->get('/artwork/heron-at-first-light')->assertOk();
    }

    public function test_the_full_set_covers_the_cases_the_public_pages_must_handle(): void
    {
        $samples = SampleArtwork::definitions();
        $this->assertCount(SampleArtwork::DEFINED, $samples);

        $states = array_count_values(array_column($samples, 'state'));
        $this->assertGreaterThanOrEqual(1, $states['draft'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $states['archived'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $states['trashed'] ?? 0);

        $photos = array_merge(...array_column($samples, 'photos'));
        $labels = array_unique(array_filter(array_column($photos, 0)));
        $this->assertContains('Front', $labels);
        $this->assertContains('Reverse', $labels);
        $this->assertContains('Detail', $labels);
        $this->assertContains(null, array_column($photos, 0), 'A photograph without a label.');
        $this->assertNotEmpty(array_filter($photos, fn (array $p) => $p[1] >= 3 * $p[2]), 'A very wide one.');
        $this->assertNotEmpty(array_filter($photos, fn (array $p) => $p[2] >= 3 * $p[1]), 'A very tall one.');
        $this->assertNotEmpty(array_filter($photos, fn (array $p) => max($p[1], $p[2]) < 480), 'One smaller than the smallest size.');

        foreach ($samples as $sample) {
            $this->assertGreaterThanOrEqual(1, count($sample['photos']));
            $this->assertLessThanOrEqual(4, count($sample['photos']));
        }

        $this->assertContains(true, array_column($samples, 'stagedPhoto'));
        $this->assertContains(true, array_column($samples, 'removedPhoto'));
        $this->assertCount(150, SampleArtwork::definitions(150));
    }
}
