<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Photos\StagedPhotos;
use App\Enums\ActivityAction;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Enums\SeriesOrderMode;
use App\Http\Controllers\Controller;
use App\Models\Photograph;
use App\Models\Series;
use App\Saving\ArtworkForm;
use App\Saving\RecordSaver;
use App\Saving\SeriesForm;
use App\Saving\ValidationLevel;
use App\Shop\MadeToOrder\CustomerNotes;
use App\Site\PublicPresenter;
use App\Support\ActivityRecorder;
use App\Support\SiteSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The studio's made-to-order series (Phase 5, work package 6): the list
 * in the order the site shows them, with its Trash; "Add a series"; the
 * editor; putting a series on the site, taking it off, hiding it; moving
 * it up and down the list; moving it to the trash and getting it back.
 *
 * Built as the pieces are (ArtworkController): save(), publish(),
 * unpublish(), archive() and discard() answer the editor's save queue in
 * JSON (App\Saving\RecordSaver) over App\Saving\SeriesForm; the others
 * are Inertia visits. Whoever may change artwork may change a series.
 *
 * All of it works whether or not made to order is offered to visitors
 * (Site settings, D-242): while it is off the list says that nothing here
 * is on the site, and nothing else changes.
 *
 * Nothing here deletes a series or a photograph for good (D-064).
 */
class SeriesController extends Controller
{
    public const UNTITLED = 'Untitled series';

    public function __construct(private readonly RecordSaver $saver, private readonly SeriesForm $form) {}

    public function index(Request $request, SiteSettings $settings): Response
    {
        $trash = $request->query('state') === 'trash';
        $query = $trash ? Series::onlyTrashed()->latest('deleted_at')->latest('id') : Series::query()->inListOrder();
        $all = $query->with(['photographs', 'styles'])->get();

        return Inertia::render('studio/series/index', [
            'series' => $all->values()->map(fn (Series $series, int $index) => [
                ...self::summary($series),
                'canMoveUp' => ! $trash && $index > 0,
                'canMoveDown' => ! $trash && $index < $all->count() - 1,
            ])->all(),
            'filters' => ['state' => $trash ? 'trash' : 'all'],
            'counts' => ['all' => Series::query()->count(), 'trash' => Series::onlyTrashed()->count()],
            // Whether visitors are offered made to order at all (Site
            // settings, D-242). Off, everything here still works and none
            // of it is on the site: the list says so.
            'offered' => $settings->madeToOrderEnabled(),
        ]);
    }

    /**
     * "Add a series": makes an untitled draft and opens its editor.
     *
     * The list names the draft it means to make with `start_id`, a uuid
     * of its own, kept as the draft's `last_save_id` until its first
     * save: the same request sent again (a double click, an answer that
     * was lost) opens that draft rather than making a second, as
     * ArtworkController::store() does.
     */
    public function store(Request $request): RedirectResponse
    {
        $startId = Str::isUuid($request->input('start_id')) ? Str::lower((string) $request->input('start_id')) : null;
        $made = $startId === null ? null : Series::query()->where('last_save_id', $startId)->first();

        if ($made !== null) {
            return to_route('studio.series.edit', $made);
        }

        $series = DB::transaction(function () use ($startId): Series {
            $series = new Series(['title' => '']);
            // New ones go to the end of the list.
            $series->forceFill(['last_save_id' => $startId, 'sort_order' => (int) Series::withTrashed()->max('sort_order') + 1])->save();
            ActivityRecorder::record(ActivityAction::Created, $series, self::UNTITLED);

            return $series;
        });

        return to_route('studio.series.edit', $series);
    }

    public function edit(Series $series, SiteSettings $settings): Response
    {
        return Inertia::render('studio/series/edit', [
            'series' => ['id' => $series->id, ...$this->saver->state($series, $this->form)],
            'options' => [
                'orderModes' => array_map(fn (SeriesOrderMode $mode) => ['value' => $mode->value, 'label' => $mode->label()], [SeriesOrderMode::Direct, SeriesOrderMode::ApprovedFirst]),
                'labelSuggestions' => ArtworkForm::LABEL_SUGGESTIONS,
                'defaultNotePrompt' => PublicPresenter::NOTE_PROMPT,
            ],
            'limits' => [
                'title' => SeriesForm::TITLE_MAX,
                'summary' => SeriesForm::SUMMARY_MAX,
                'description' => SeriesForm::DESCRIPTION_MAX,
                'leadTime' => SeriesForm::LEAD_TIME_MAX,
                'notePrompt' => SeriesForm::NOTE_PROMPT_MAX,
                'customerNote' => CustomerNotes::MAX,
                'photos' => SeriesForm::PHOTOS_MAX,
                'styles' => SeriesForm::STYLES_MAX,
                'styleLabel' => SeriesForm::STYLE_LABEL_MAX,
                'photoLabel' => (int) config('photos.label_max', 100),
                'photoCaption' => (int) config('photos.caption_max', 200),
                'altText' => (int) config('photos.alt_text_max', 1000),
                'photoBytes' => (int) config('photos.upload.max_bytes'),
            ],
            // Its page is there only while made to order is offered.
            'publicHref' => $settings->madeToOrderEnabled() && $series->isOnSite() && $series->slug !== null ? PublicPresenter::seriesHref($series->slug) : null,
        ]);
    }

    public function save(Request $request, Series $series): JsonResponse
    {
        return $this->saver->save($request, $series, $this->form);
    }

    public function publish(Request $request, Series $series): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $series,
            $this->form,
            fn (Series $series, int $version) => $series->publish(ifVersion: $version),
            requires: ValidationLevel::Publish,
            action: ActivityAction::Published,
            refusal: "The series can't go on the site yet.",
        );
    }

    /** "Take off the site": back to a draft. Its address is kept. */
    public function unpublish(Request $request, Series $series): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $series,
            $this->form,
            fn (Series $series, int $version) => $series->unpublish($version),
            action: ActivityAction::Unpublished,
        );
    }

    /** "Hide": kept in the studio, off the site, marked Hidden. */
    public function archive(Request $request, Series $series): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $series,
            $this->form,
            fn (Series $series, int $version) => $series->archive($version),
            action: ActivityAction::Hidden,
        );
    }

    /**
     * "Discard changes" on a series on the site: the photographs added
     * since the last Save become removed photos, still recoverable
     * (StagedPhotos::discard), as for a piece.
     */
    public function discard(Request $request, Series $series, StagedPhotos $staged): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $series,
            $this->form,
            fn (Series $series, int $version) => $staged->discardWaiting($series, $version),
        );
    }

    /**
     * One place up or down the list, which is the order of the site's
     * "Made to order" page. Every series is numbered afresh, so the order
     * is always whole.
     */
    public function move(Request $request, Series $series): RedirectResponse
    {
        /** @var array{direction: 'up'|'down'} $data */
        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);

        DB::transaction(function () use ($series, $data): void {
            $ids = Series::query()->inListOrder()->lockForUpdate()->pluck('id')->map(intval(...))->all();
            $at = array_search($series->id, $ids, true);

            if (! is_int($at)) {
                return;
            }

            $to = $at + ($data['direction'] === 'up' ? -1 : 1);

            if ($to < 0 || $to >= count($ids)) {
                return;
            }

            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];

            // Not a change to the series itself: its version, which the
            // editor's saves are guarded by, stays as it is.
            foreach ($ids as $position => $id) {
                Series::query()->whereKey($id)->where(fn ($query) => $query->whereNull('sort_order')->orWhere('sort_order', '!=', $position + 1))
                    ->toBase()->update(['sort_order' => $position + 1]);
            }

            ActivityRecorder::record(ActivityAction::Changed, $series, $series->photoOwnerLabel().' (moved '.$data['direction'].' the list)');
        });

        return back();
    }

    /**
     * Moves a series to the trash, whatever its status; it keeps that
     * status, so restoring it puts it back exactly as it was. Its
     * photographs' public copies are withdrawn (HasPhotographs). An
     * order that names it keeps its own words.
     */
    public function moveToTrash(Series $series): RedirectResponse
    {
        DB::transaction(function () use ($series): void {
            $series->delete();
            ActivityRecorder::record(ActivityAction::Trashed, $series, $series->photoOwnerLabel());
        });

        return to_route('studio.series.index');
    }

    public function restore(Series $series): RedirectResponse
    {
        if ($series->trashed()) {
            DB::transaction(function () use ($series): void {
                $series->restore();
                ActivityRecorder::record(ActivityAction::Restored, $series, $series->photoOwnerLabel());
            });
        }

        return back();
    }

    /**
     * A row of the list. Expects `photographs` and `styles` loaded.
     *
     * @return array<string, mixed>
     */
    private static function summary(Series $series): array
    {
        $photo = $series->trashed() ? null : $series->photographs->first(fn (Photograph $photo) => $photo->state === PhotoState::Live && $photo->hasSizes());
        $size = $photo !== null ? ($photo->sizes['thumbnail'] ?? null) : null;

        return [
            'id' => $series->id,
            'title' => $series->title !== '' ? $series->title : self::UNTITLED,
            'hasTitle' => $series->title !== '',
            'status' => $series->status->value,
            'statusLabel' => $series->status->label(),
            'onSite' => $series->status === ListingStatus::Published,
            'orderMode' => $series->order_mode->label(),
            'price' => $series->base_price_cents !== null ? '$'.ArtworkForm::dollars($series->base_price_cents) : null,
            'styles' => $series->styles->where('is_active', true)->count(),
            'cover' => $photo !== null && $size !== null ? [
                'url' => route('studio.series.photos.size', ['series' => $series->id, 'photo' => $photo->id, 'size' => 'thumbnail']),
                'width' => $size['width'],
                'height' => $size['height'],
            ] : null,
            'changedAgo' => $series->updated_at?->diffForHumans(),
            'changedAt' => $series->updated_at?->toIso8601String(),
            'trashed' => $series->trashed(),
            'trashedAgo' => $series->deleted_at?->diffForHumans(),
            'trashedAt' => $series->deleted_at?->toIso8601String(),
        ];
    }
}
