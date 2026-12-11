<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Enums\SeriesOrderMode;
use App\Models\Artwork;
use App\Models\OrderItem;
use App\Models\Photograph;
use App\Models\Series;
use App\Models\SeriesStyle;
use App\Models\User;
use App\Saving\SeriesForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The studio's made-to-order series (Phase 5, work package 6): the list,
 * "Add a series", the editor's save contract (the same as a piece's),
 * styles and which photographs show them, what a series needs before it
 * goes on the site, its order in the list, the trash, and the log.
 */
class SeriesSaveTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return TestResponse<Response>
     */
    private function save(Series $series, array $values, ?int $lockVersion = null, ?string $saveId = null): TestResponse
    {
        return $this->actingAs($this->editor)->putJson("/studio/made-to-order/{$series->id}", [
            'save_id' => $saveId ?? (string) Str::uuid(),
            'lock_version' => $lockVersion ?? $this->version($series),
            'values' => $values,
        ]);
    }

    /**
     * The whole state as the editor sends it: what is stored, with $changes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function values(Series $series, array $changes = []): array
    {
        return [...app(SeriesForm::class)->values(Series::withTrashed()->findOrFail($series->id)), ...$changes];
    }

    private function version(Series $series): int
    {
        return (int) Series::withTrashed()->whereKey($series->id)->value('lock_version');
    }

    /**
     * @return TestResponse<Response>
     */
    private function act(Series $series, string $action): TestResponse
    {
        return $this->actingAs($this->editor)->postJson("/studio/made-to-order/{$series->id}/{$action}", ['lock_version' => $this->version($series)]);
    }

    /**
     * @return array{id: int, label: string, alt_text: string, replaces: null}
     */
    private function item(Photograph $photo, string $alt = 'A felted pig on a table'): array
    {
        return ['id' => $photo->id, 'label' => $photo->label ?? '', 'alt_text' => $alt, 'replaces' => null];
    }

    /**
     * @param  list<int>  $photos
     * @return array{id: int|null, label: string, price: string, photos: list<int>}
     */
    private function style(?int $id, string $label, string $price = '', array $photos = []): array
    {
        return ['id' => $id, 'label' => $label, 'price' => $price, 'photos' => $photos];
    }

    /** @return list<int> */
    private function photosOf(SeriesStyle|int $style): array
    {
        return DB::table('photograph_series_style')->where('series_style_id', is_int($style) ? $style : $style->id)
            ->orderBy('position')->orderBy('photograph_id')->pluck('photograph_id')->map(intval(...))->all();
    }

    private function activityCount(ActivityAction $action): int
    {
        return DB::table('activity_log')->where('action', $action->value)->where('subject_type', 'Series')->count();
    }

    /** A draft with a title, a price, and one prepared, described photograph. */
    private function readySeries(): Series
    {
        $series = Series::factory()->orderedDirectly()->create(['title' => 'Felted animals', 'base_price_cents' => 8500]);
        $this->upload($this->editor, $series)->forceFill(['alt_text' => 'A felted pig on a table'])->save();

        return $series->refresh();
    }

    // The list and "Add a series" ------------------------------------------

    public function test_the_list_shows_each_series_in_the_sites_order_and_adding_one_opens_its_editor(): void
    {
        $this->actingAs($this->editor)->get('/studio/made-to-order')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('studio/series/index')->where('series', [])->where('counts', ['all' => 0, 'trash' => 0]));

        $startId = (string) Str::uuid();
        $response = $this->post('/studio/made-to-order', ['start_id' => $startId]);
        $series = Series::query()->firstOrFail();

        $response->assertRedirect("/studio/made-to-order/{$series->id}/edit");
        $this->assertSame(['', ListingStatus::Draft, SeriesOrderMode::ApprovedFirst, true, 1], [$series->title, $series->status, $series->order_mode, $series->accepts_notes, $series->sort_order]);
        $this->assertSame(1, $this->activityCount(ActivityAction::Created));

        // The same press again (a double click, a lost answer) opens the same draft.
        $this->post('/studio/made-to-order', ['start_id' => $startId])->assertRedirect("/studio/made-to-order/{$series->id}/edit");
        $this->assertSame(1, Series::query()->count());

        $second = Series::factory()->orderedDirectly()->create(['title' => 'Ornaments', 'base_price_cents' => 3250, 'sort_order' => 2]);
        SeriesStyle::factory()->for($second)->count(2)->create();
        SeriesStyle::factory()->for($second)->inactive()->create();

        $this->get('/studio/made-to-order')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('series.0.title', 'Untitled series')
            ->where('series.0.hasTitle', false)
            ->where('series.0.orderMode', 'Approved by you first')
            ->where('series.0.canMoveUp', false)
            ->where('series.0.canMoveDown', true)
            ->where('series.1.title', 'Ornaments')
            ->where('series.1.price', '$32.50')
            ->where('series.1.styles', 2)
            ->where('series.1.orderMode', 'Bought directly')
            ->where('series.1.canMoveDown', false)
            ->where('counts', ['all' => 2, 'trash' => 0]));
    }

    public function test_move_up_and_down_change_the_order_the_site_shows_and_nothing_else(): void
    {
        [$a, $b, $c] = [
            Series::factory()->create(['title' => 'A', 'sort_order' => null]),
            Series::factory()->create(['title' => 'B', 'sort_order' => null]),
            Series::factory()->create(['title' => 'C', 'sort_order' => null]),
        ];
        $order = fn (): array => Series::query()->inListOrder()->pluck('title')->all();
        $this->actingAs($this->editor);

        $this->post("/studio/made-to-order/{$c->id}/move", ['direction' => 'up'])->assertRedirect();
        $this->assertSame(['A', 'C', 'B'], $order());
        $this->post("/studio/made-to-order/{$a->id}/move", ['direction' => 'down'])->assertRedirect();
        $this->assertSame(['C', 'A', 'B'], $order());
        $this->post("/studio/made-to-order/{$c->id}/move", ['direction' => 'up'])->assertRedirect();
        $this->post("/studio/made-to-order/{$b->id}/move", ['direction' => 'down'])->assertRedirect();
        $this->assertSame(['C', 'A', 'B'], $order(), 'at either end, nothing moves');
        $this->post("/studio/made-to-order/{$b->id}/move", ['direction' => 'sideways'])->assertSessionHasErrors('direction');

        $this->assertSame([0, 0, 0], [$this->version($a), $this->version($b), $this->version($c)], 'an editor open on one is not disturbed');
        $this->assertSame([1, 2, 3], Series::query()->inListOrder()->pluck('sort_order')->all());
    }

    // The editor and its save ----------------------------------------------

    public function test_the_editor_receives_the_stored_state_and_its_limits(): void
    {
        $series = Series::factory()->orderedDirectly()->create(['title' => 'Felted animals', 'base_price_cents' => 8550, 'note_prompt' => null, 'lead_time' => 'Three weeks']);
        $photo = Photograph::factory()->ready()->forSeries($series)->create(['label' => 'Pig', 'alt_text' => 'A pig']);
        $style = SeriesStyle::factory()->for($series)->create(['label' => 'Pig', 'price_adjustment_cents' => -250]);
        DB::table('photograph_series_style')->insert(['series_style_id' => $style->id, 'photograph_id' => $photo->id, 'position' => 0]);
        SeriesStyle::factory()->for($series)->inactive()->create(['label' => 'Retired']);

        $this->actingAs($this->editor)->get("/studio/made-to-order/{$series->id}/edit")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/series/edit')
                ->where('series.id', $series->id)
                ->where('series.lock_version', 0)
                ->where('series.status', 'draft')
                ->where('series.slug', null)
                ->where('series.values.title', 'Felted animals')
                ->where('series.values.order_mode', 'direct')
                ->where('series.values.price', '85.50')
                ->where('series.values.lead_time', 'Three weeks')
                ->where('series.values.accepts_notes', true)
                ->where('series.values.note_prompt', '')
                ->where('series.values.photos', [['id' => $photo->id, 'label' => 'Pig', 'caption' => '', 'alt_text' => 'A pig', 'replaces' => null]])
                ->where('limits.photoCaption', 200)
                ->where('series.values.styles', [['id' => $style->id, 'label' => 'Pig', 'price' => '-2.50', 'photos' => [$photo->id]]])
                ->where('options.orderModes', [['value' => 'direct', 'label' => 'Bought directly'], ['value' => 'approved_first', 'label' => 'Approved by you first']])
                ->where('limits.customerNote', 500)
                ->where('publicHref', null)
                ->etc());
    }

    public function test_a_draft_saves_itself_field_by_field_with_its_styles_and_their_photographs(): void
    {
        $series = Series::factory()->create(['title' => '']);
        $pig = $this->upload($this->editor, $series);
        $sheep = $this->upload($this->editor, $series, $this->samples->png());

        $response = $this->save($series, $this->values($series, [
            'title' => '  Felted animals ',
            'summary' => 'Small animals.',
            'description' => '<p>By <strong>hand</strong>.</p><script>alert(1)</script><img src="x">',
            'order_mode' => 'direct',
            'price' => '85.5',
            'lead_time' => ' About three weeks ',
            'accepts_notes' => true,
            'note_prompt' => 'A colour?',
            'photos' => [$this->item($sheep, 'A sheep'), $this->item($pig, 'A pig')],
            'styles' => [
                $this->style(null, ' Pig ', '', [$pig->id, $sheep->id]),
                $this->style(null, 'Sheep', '+10', [$sheep->id]),
                $this->style(null, 'Highland cow', '−5.25'),
            ],
        ]));

        $response->assertOk()->assertJsonPath('outcome', 'saved')->assertJsonPath('record.lock_version', 1);
        $series->refresh();

        $this->assertSame(['Felted animals', 'Small animals.', 'About three weeks', 'A colour?'], [$series->title, $series->summary, $series->lead_time, $series->note_prompt]);
        $this->assertSame([SeriesOrderMode::Direct, 8550, true], [$series->order_mode, $series->base_price_cents, $series->accepts_notes]);
        $this->assertStringContainsString('<strong>hand</strong>', (string) $series->description);
        $this->assertStringNotContainsString('script', (string) $series->description);
        $this->assertStringNotContainsString('<img', (string) $series->description);

        $styles = $series->styles()->get();
        $this->assertSame(['Pig', 'Sheep', 'Highland cow'], $styles->pluck('label')->all());
        $this->assertSame([0, 1000, -525], $styles->pluck('price_adjustment_cents')->all());
        $this->assertSame([$sheep->id, $pig->id], $this->photosOf($styles[0]), 'in the order of the series\' own list: her first that shows it is the style\'s first');
        $this->assertSame([$sheep->id], $this->photosOf($styles[1]));
        $this->assertSame([], $this->photosOf($styles[2]));
        $this->assertSame(2, Photograph::query()->where('series_id', $series->id)->count(), 'a photograph that shows two styles is stored once');

        // The answer carries each new style's number, and what it adds as she would type it.
        $response->assertJsonPath('record.values.styles.1.id', $styles[1]->id)->assertJsonPath('record.values.styles.2.price', '-5.25');
        $this->assertSame(0, $this->activityCount(ActivityAction::Changed), 'a draft\'s autosaves are not worth a line in the log');

        // A second save from an editor that has not learnt the numbers yet makes no second copy.
        $this->save($series, $this->values($series, ['styles' => [
            $this->style(null, 'Pig', '', [$pig->id]),
            $this->style(null, 'Sheep', '10', [$sheep->id]),
            $this->style(null, 'Highland cow', '-5.25'),
        ]]))->assertOk();
        $this->assertSame($styles->pluck('id')->all(), $series->styles()->pluck('id')->all());
        $this->assertSame([$pig->id], $this->photosOf($styles[0]));

        // A field that cannot be saved is said; the others are saved.
        $this->save($series, $this->values($series, ['price' => 'eighty', 'summary' => 'Changed']))
            ->assertStatus(422)->assertJsonPath('outcome', 'invalid')->assertJsonPath('errors.price.0', 'The price must be a number, such as 85.');
        $this->assertSame(['Changed', 8550], [$series->refresh()->summary, $series->base_price_cents]);
    }

    public function test_a_style_shows_only_photographs_of_its_own_series_whatever_is_sent(): void
    {
        $series = Series::factory()->create();
        $own = Photograph::factory()->ready()->forSeries($series)->create();
        $removed = Photograph::factory()->ready()->forSeries($series)->create();
        $removed->delete();
        $anothers = Photograph::factory()->ready()->forSeries(Series::factory()->create())->create();
        $pieces = Photograph::factory()->ready()->for(Artwork::factory())->create();
        $style = SeriesStyle::factory()->for($series)->create(['label' => 'Pig']);
        $othersStyle = SeriesStyle::factory()->for(Series::factory()->create())->create(['label' => 'Fox']);

        foreach ([$anothers->id, $pieces->id, 999999] as $foreign) {
            $this->save($series, $this->values($series, ['styles' => [$this->style($style->id, 'Pig', '', [$own->id, $foreign])]]))
                ->assertStatus(422)->assertJsonPath('outcome', 'invalid')
                ->assertJsonPath('errors', fn (array $errors) => ($errors['styles.0.photos.1'][0] ?? null) === 'A style can only show photos of this series. Reload the page.');
        }

        $this->assertSame([], $this->photosOf($style), 'refused whole: not even the photograph that was its own');
        $this->assertSame(0, DB::table('photograph_series_style')->count());

        // A style of another series cannot be taken over by its number.
        $this->save($series, $this->values($series, ['styles' => [$this->style($othersStyle->id, 'Stolen')]]))
            ->assertStatus(422)->assertJsonPath('outcome', 'invalid');
        $this->assertSame(['Fox', $othersStyle->series_id], [$othersStyle->refresh()->label, $othersStyle->series_id]);

        // Its own photographs are taken, a removed one too (restoring it brings its tick back); the same twice is refused.
        $this->save($series, $this->values($series, ['styles' => [$this->style($style->id, 'Pig', '', [$own->id, $removed->id])]]))
            ->assertOk()->assertJsonPath('outcome', 'saved');
        $this->assertSame([$own->id, $removed->id], $this->photosOf($style));
        $this->save($series, $this->values($series, ['styles' => [$this->style($style->id, 'Pig', '', [$own->id, $own->id])]]))
            ->assertStatus(422)->assertJsonPath('outcome', 'invalid');

        // Directly in the database, the rule still holds for what the form writes: nothing of another owner got in.
        $this->assertSame([$series->id], Photograph::withTrashed()->whereIn('id', $this->photosOf($style))->pluck('series_id')->unique()->values()->all());
    }

    public function test_styles_are_renamed_reordered_and_removed_and_refused_in_plain_words(): void
    {
        $series = Series::factory()->create();
        $photo = Photograph::factory()->ready()->forSeries($series)->create();
        $pig = SeriesStyle::factory()->for($series)->create(['label' => 'Pig', 'sort_order' => 0]);
        $sheep = SeriesStyle::factory()->for($series)->create(['label' => 'Sheep', 'sort_order' => 1]);
        DB::table('photograph_series_style')->insert(['series_style_id' => $pig->id, 'photograph_id' => $photo->id, 'position' => 0]);

        // The two swap names and places in one save.
        $this->save($series, $this->values($series, ['styles' => [$this->style($sheep->id, 'Pig'), $this->style($pig->id, 'Sheep', '', [$photo->id])]]))
            ->assertOk()->assertJsonPath('outcome', 'saved');
        $this->assertSame([$sheep->id => 'Pig', $pig->id => 'Sheep'], $series->styles()->pluck('label', 'id')->all());

        $refused = [
            [[$this->style($pig->id, ''), $this->style($sheep->id, 'Pig')], 'styles.0.label', 'Give this style a name, such as “Pig” or “Sheep”.'],
            [[$this->style($pig->id, 'pig'), $this->style($sheep->id, 'Pig')], 'styles.0.label', 'Two styles have the same name. Give each a different one.'],
            [[$this->style($pig->id, 'Píg'), $this->style($sheep->id, 'Pig')], 'styles.1.label', 'Two styles have the same name. Give each a different one.'],
            [[$this->style($pig->id, str_repeat('x', 61))], 'styles.0.label', 'Keep the style’s name to 60 characters or fewer.'],
            [[$this->style($pig->id, 'Sheep', 'ten')], 'styles.0.price', 'What a style adds must be a number, such as 10, or -5 to take off. Leave it empty for the same price.'],
            [[$this->style($pig->id, 'Sheep', '10,50')], 'styles.0.price', 'What a style adds must be a number, such as 10, or -5 to take off. Leave it empty for the same price.'],
        ];

        foreach ($refused as [$styles, $key, $message]) {
            $this->save($series, $this->values($series, ['styles' => $styles]))
                ->assertStatus(422)->assertJsonPath('outcome', 'invalid')->assertJsonPath('errors', fn (array $errors) => ($errors[$key][0] ?? null) === $message);
        }

        $this->assertSame([$sheep->id => 'Pig', $pig->id => 'Sheep'], $series->styles()->pluck('label', 'id')->all(), 'nothing of a refused list was written');

        // Removed: the style and its ticks go; the photograph stays.
        $this->save($series, $this->values($series, ['styles' => [$this->style($sheep->id, 'Pig')]]))->assertOk()->assertJsonPath('outcome', 'saved');
        $this->assertSame([$sheep->id], $series->styles()->pluck('id')->all());
        $this->assertSame(0, DB::table('photograph_series_style')->count());
        $this->assertNotNull(Photograph::query()->find($photo->id));
    }

    public function test_removing_or_renaming_a_style_leaves_an_order_that_named_it_as_it_was(): void
    {
        $series = Series::factory()->orderedDirectly()->create(['title' => 'Felted animals']);
        $style = SeriesStyle::factory()->for($series)->create(['label' => 'Pig', 'price_adjustment_cents' => 500]);
        $item = OrderItem::factory()->create([
            'kind' => 'made_to_order', 'artwork_id' => null, 'series_id' => $series->id, 'series_style_id' => $style->id,
            'title' => 'Felted animals', 'description' => 'Made to order, Pig', 'options' => ['style' => 'Pig'],
            'unit_price_cents' => 9000, 'customer_note' => 'Pink, please',
        ]);
        $before = collect((array) DB::table('order_items')->where('id', $item->id)->first())->except(['series_style_id', 'updated_at'])->all();

        $this->save($series, $this->values($series, ['title' => 'Renamed', 'price' => '200', 'styles' => [$this->style($style->id, 'Piglet', '50')]]))->assertOk()->assertJsonPath('outcome', 'saved');
        $this->assertSame($style->id, DB::table('order_items')->where('id', $item->id)->value('series_style_id'));

        $this->save($series, $this->values($series, ['styles' => []]))->assertOk()->assertJsonPath('outcome', 'saved');

        $after = (array) DB::table('order_items')->where('id', $item->id)->first();
        $this->assertNull($after['series_style_id'], 'only the link to the removed style is cleared');
        $this->assertSame($before, collect($after)->except(['series_style_id', 'updated_at'])->all());
        $this->assertSame('Made to order, Pig', $item->refresh()->kindInWords());
    }

    // Going on the site -----------------------------------------------------

    public function test_putting_a_series_on_the_site_says_plainly_what_is_missing(): void
    {
        $series = Series::factory()->orderedDirectly()->create(['title' => '', 'base_price_cents' => null]);

        $this->act($series, 'publish')->assertStatus(422)
            ->assertJsonPath('message', "The series can't go on the site yet.")
            ->assertJsonPath('errors.title.0', 'Give the series a title.')
            ->assertJsonPath('errors.photos.0', 'Add at least one photo of the series.')
            ->assertJsonPath('errors.price.0', 'Give a price, because a piece from this series is bought directly.');
        $this->assertSame(ListingStatus::Draft, $series->refresh()->status);

        $photo = $this->upload($this->editor, $series);
        $series->forceFill(['title' => 'Felted animals', 'base_price_cents' => 0])->save();
        SeriesStyle::factory()->for($series)->create(['label' => 'Pig', 'price_adjustment_cents' => 0]);

        $this->act($series, 'publish')->assertStatus(422)
            ->assertJsonPath('errors.price.0', 'Give a price above 0, because a piece from this series is bought directly.')
            ->assertJsonPath('errors', fn (array $errors) => ($errors['photos.0.alt_text'][0] ?? null) === 'Describe what this photo shows, for people who cannot see it.')
            ->assertJsonMissingPath('errors.title');

        // A style may not take the price to nothing.
        $series->forceFill(['base_price_cents' => 2000])->save();
        $photo->forceFill(['alt_text' => 'A felted pig'])->save();
        SeriesStyle::query()->where('series_id', $series->id)->update(['price_adjustment_cents' => -2000]);
        $this->act($series, 'publish')->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => ($errors['styles.0.price'][0] ?? null) === 'This would bring the price of this style to 0 or less. Take off less than the series’ price.');

        // A series that is asked for first needs no price at all.
        $series->forceFill(['order_mode' => SeriesOrderMode::ApprovedFirst, 'base_price_cents' => null])->save();
        $this->act($series, 'publish')->assertOk()->assertJsonPath('record.status', 'published');
    }

    public function test_going_on_the_site_fixes_the_address_and_later_changes_are_saved_whole_or_not_at_all(): void
    {
        $series = $this->readySeries();
        $photo = Photograph::query()->where('series_id', $series->id)->firstOrFail();
        $this->assertSame([], $this->publicFilesOf($photo), 'a draft\'s photographs are private');

        $this->act($series, 'publish')->assertOk()->assertJsonPath('record.status', 'published')->assertJsonPath('record.slug', 'felted-animals');
        $this->assertNotSame([], $this->publicFilesOf($photo));
        $this->assertSame(1, $this->activityCount(ActivityAction::Published));
        $this->actingAs($this->editor)->get("/studio/made-to-order/{$series->id}/edit")
            ->assertInertia(fn (Assert $page) => $page->where('publicHref', '/made-to-order/felted-animals')->etc());

        // One bad field refuses the whole save of a series on the site.
        $this->save($series, $this->values($series, ['title' => 'Felted farm animals', 'price' => '']))
            ->assertStatus(422)->assertJsonPath('errors.price.0', 'Give a price, because a piece from this series is bought directly.');
        $this->assertSame('Felted animals', $series->refresh()->title);

        $this->save($series, $this->values($series, ['title' => 'Felted farm animals', 'styles' => [$this->style(null, 'Pig', '', [$photo->id])]]))
            ->assertOk()->assertJsonPath('outcome', 'saved');
        $series->refresh();
        $this->assertSame(['Felted farm animals', 'felted-animals'], [$series->title, $series->slug], 'the address stays when the title changes');
        $this->assertSame(1, $this->activityCount(ActivityAction::Changed));

        // A photograph added now stays private until Save takes it.
        $added = $this->upload($this->editor, $series, $this->samples->png());
        $this->assertSame(PhotoState::Staged, $added->refresh()->state);
        $this->assertSame([], $this->publicFilesOf($added));
        $this->act($series, 'discard')->assertOk();
        $this->assertTrue($added->refresh()->trashed());

        // Off the site, hidden, and back: the address never changes.
        $this->act($series, 'unpublish')->assertOk()->assertJsonPath('record.status', 'draft');
        $this->assertSame([], $this->publicFilesOf($photo));
        $this->act($series, 'publish')->assertOk();
        $this->act($series, 'archive')->assertOk()->assertJsonPath('record.status', 'archived');
        $this->assertSame('felted-animals', $series->refresh()->slug);
        $this->assertSame([1, 1], [$this->activityCount(ActivityAction::Unpublished), $this->activityCount(ActivityAction::Hidden)]);

        // An old version is told the current state and writes nothing.
        $this->save($series, $this->values($series, ['title' => 'From an old tab']), lockVersion: 0)->assertStatus(409);
        $this->assertSame('Felted farm animals', $series->refresh()->title);
    }

    public function test_the_trash_keeps_a_series_as_it_was_and_nothing_deletes_one_for_good(): void
    {
        $series = $this->readySeries();
        $this->act($series, 'publish')->assertOk();
        $photo = Photograph::query()->where('series_id', $series->id)->firstOrFail();
        $this->actingAs($this->editor);

        $this->delete("/studio/made-to-order/{$series->id}")->assertRedirect('/studio/made-to-order');
        $this->assertTrue($series->refresh()->trashed());
        $this->assertSame(ListingStatus::Published, $series->status);
        $this->assertSame([], $this->publicFilesOf($photo), 'off the site at once');
        $this->get("/studio/made-to-order/{$series->id}/edit")->assertNotFound();
        $this->save($series, $this->values($series, ['title' => 'Changed in the trash']))->assertNotFound();
        $this->get("/studio/made-to-order/{$series->id}/photos")->assertNotFound();

        $this->get('/studio/made-to-order?state=trash')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.state', 'trash')->where('series.0.id', $series->id)->where('series.0.trashed', true)->where('series.0.cover', null)->etc());
        $this->get('/studio/made-to-order')->assertInertia(fn (Assert $page) => $page->where('series', [])->where('counts', ['all' => 0, 'trash' => 1]));

        $this->post("/studio/made-to-order/{$series->id}/restore")->assertRedirect();
        $this->assertFalse($series->refresh()->trashed());
        $this->assertNotSame([], $this->publicFilesOf($photo), 'back on the site just as it was');
        $this->assertSame([1, 1], [$this->activityCount(ActivityAction::Trashed), $this->activityCount(ActivityAction::Restored)]);

        $this->delete("/studio/made-to-order/{$series->id}/photos/{$photo->id}")->assertStatus(405);
        $this->assertSame(1, Series::withTrashed()->count());
    }

    public function test_the_log_links_to_a_series(): void
    {
        $series = $this->readySeries();
        $this->act($series, 'publish')->assertOk();

        $this->actingAs(User::factory()->administrator()->create())->get('/studio/activity')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entries.0.url', fn (?string $url): bool => str_ends_with((string) $url, '/studio/made-to-order/'.$series->id.'/edit')));
    }
}
