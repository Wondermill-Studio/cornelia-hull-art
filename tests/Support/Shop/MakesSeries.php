<?php

namespace Tests\Support\Shop;

use App\Enums\SeriesOrderMode;
use App\Models\Photograph;
use App\Models\Series;
use App\Models\SeriesStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Made-to-order series for tests: on the site, with photograph rows whose
 * sizes are recorded as made (no files), and styles that say which
 * photographs show them. Everything here is made up.
 *
 * @mixin TestCase
 */
trait MakesSeries
{
    /**
     * A series on the site, bought directly unless told otherwise, with
     * one ready photograph.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function publicSeries(array $attributes = [], int $photos = 1, bool $publish = true): Series
    {
        $series = Series::factory()->create([
            'title' => 'Felted Animals',
            'order_mode' => SeriesOrderMode::Direct,
            'base_price_cents' => 8500,
            'lead_time' => 'About three weeks',
            ...$attributes,
        ]);

        for ($i = 0; $i < $photos; $i++) {
            $this->seriesPhoto($series, 'Photo '.($i + 1));
        }

        if ($publish) {
            $series->publish();
        }

        return $series->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function seriesPhoto(Series $series, string $label = 'Front', array $attributes = []): Photograph
    {
        return Photograph::factory()->ready()->forSeries($series)->create([
            'label' => $label,
            'alt_text' => 'A picture called '.$label,
            'position' => (int) Photograph::withTrashed()->where('series_id', $series->id)->max('position') + 1,
            ...$attributes,
        ]);
    }

    /**
     * A style of a series, shown by the photographs given.
     *
     * @param  list<Photograph>  $photos
     */
    protected function styleOf(Series $series, string $label, int $addsCents = 0, array $photos = [], bool $active = true): SeriesStyle
    {
        $style = SeriesStyle::query()->create([
            'series_id' => $series->id,
            'label' => $label,
            'price_adjustment_cents' => $addsCents,
            'is_active' => $active,
            'sort_order' => (int) SeriesStyle::query()->where('series_id', $series->id)->max('sort_order') + 1,
        ]);

        foreach ($photos as $position => $photo) {
            DB::table('photograph_series_style')->insert(['series_style_id' => $style->id, 'photograph_id' => $photo->id, 'position' => $position]);
        }

        return $style;
    }

    /**
     * "Add to cart" on a series' page.
     *
     * @return TestResponse<Response>
     */
    protected function addFromSeries(Series $series, ?string $style = null, int|string $quantity = 1, ?string $note = null): TestResponse
    {
        return $this->post('/cart/items', array_filter([
            'series' => $series->slug,
            'style' => $style,
            'quantity' => $quantity,
            'note' => $note,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * A series page's props.
     *
     * @return array<string, mixed>
     */
    protected function seriesPage(Series $series, ?string $style = null): array
    {
        $response = $this->get('/made-to-order/'.$series->slug.($style !== null ? '?style='.$style : ''))->assertOk();

        /** @var array<string, mixed> $props */
        $props = $response->viewData('page')['props'];

        return $props;
    }
}
