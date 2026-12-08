<?php

namespace Tests\Feature\Site;

use App\Demo\SampleSeries;
use App\Enums\ListingStatus;
use App\Enums\SeriesOrderMode;
use App\Models\Photograph;
use App\Models\Series;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `php artisan demo:series` (Phase 5, work package 6): invented series
 * with painted photographs, made once, restored when run again, moved to
 * the trash on `--remove`, and refused anywhere real.
 */
class DemoSeriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['originals', 'derivatives', 'public', 'temp'] as $disk) {
            Storage::fake((string) config("photos.disks.{$disk}"));
        }
    }

    public function test_it_makes_the_samples_once_shows_them_and_touches_nothing_else(): void
    {
        $own = Series::factory()->published()->create(['title' => 'Her own series']);

        $this->assertSame(0, Artisan::call('demo:series'), Artisan::output());

        $samples = Series::query()->where('source_ref', 'like', SampleSeries::MARK.'%')->inListOrder()->get();
        $this->assertCount(3, $samples);
        $this->assertSame(1, $samples->where('order_mode', SeriesOrderMode::ApprovedFirst)->count(), 'one that is asked for first');
        $this->assertSame(2, $samples->where('order_mode', SeriesOrderMode::Direct)->count());

        foreach ($samples as $series) {
            $this->assertSame(ListingStatus::Published, $series->status, $series->title);
            $this->assertGreaterThan(0, Photograph::query()->where('series_id', $series->id)->count(), $series->title);
            $this->get('/made-to-order/'.$series->slug)->assertOk();
        }

        // A photograph that shows two styles is stored once.
        $this->assertGreaterThan(Photograph::query()->whereNotNull('series_id')->count(), DB::table('photograph_series_style')->count() + 1);
        $this->assertSame(
            DB::table('photograph_series_style')->count(),
            DB::table('photograph_series_style')
                ->join('photographs', 'photographs.id', '=', 'photograph_series_style.photograph_id')
                ->join('series_styles', 'series_styles.id', '=', 'photograph_series_style.series_style_id')
                ->whereColumn('photographs.series_id', 'series_styles.series_id')->count(),
            'every style shows only photographs of its own series',
        );

        // Again: no second copy, and a sample she changed stays changed.
        $first = $samples->firstOrFail();
        $first->forceFill(['title' => 'Changed in the studio'])->save();
        $photos = Photograph::withTrashed()->count();
        $this->assertSame(0, Artisan::call('demo:series'));
        $this->assertSame(4, Series::withTrashed()->count());
        $this->assertSame($photos, Photograph::withTrashed()->count());
        $this->assertSame('Changed in the studio', $first->refresh()->title);

        // Removal: to the trash, nothing deleted, and her own series left alone.
        $this->assertSame(0, Artisan::call('demo:series', ['--remove' => true]));
        $this->assertSame(3, Series::onlyTrashed()->count());
        $this->assertSame(4, Series::withTrashed()->count());
        $this->assertFalse($own->refresh()->trashed());
        $this->get('/made-to-order/'.$first->slug)->assertNotFound();

        // And back.
        $this->assertSame(0, Artisan::call('demo:series'));
        $this->assertSame(0, Series::onlyTrashed()->count());
        $this->get('/made-to-order/'.$first->slug)->assertOk();
    }

    public function test_it_refuses_anywhere_that_is_not_a_development_or_test_copy(): void
    {
        foreach (['production', 'staging'] as $environment) {
            $this->app['env'] = $environment;

            $this->assertSame(1, Artisan::call('demo:series'));
            $this->assertStringContainsString('never here', Artisan::output());
            $this->assertSame(1, Artisan::call('demo:series', ['--remove' => true]));
        }

        $this->app['env'] = 'testing';
        $this->assertSame(0, Series::withTrashed()->count());
    }
}
