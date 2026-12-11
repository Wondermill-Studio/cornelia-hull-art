<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Photos\StagedPhotos;
use App\Enums\ActivityAction;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\SalesMethod;
use App\Http\Controllers\Controller;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Models\Subject;
use App\Saving\ArtworkForm;
use App\Saving\RecordSaver;
use App\Saving\ValidationLevel;
use App\Site\PublicCatalog;
use App\Support\ActivityRecorder;
use App\Support\Studio\ArtworkListFilters;
use App\Support\Studio\ArtworkSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The studio's pieces (work packages 7 and 8): the list with its search,
 * filters and Trash; "Add a piece" and its wizard; the editor; putting a
 * piece on the site, taking it off, hiding it; moving it to the trash and
 * getting it back.
 *
 * save(), publish(), unpublish(), archive() and discard() answer the editor's
 * save queue in JSON (App\Saving\RecordSaver); the others are Inertia visits.
 * The wizard and the editor are two screens over the same form
 * (App\Saving\ArtworkForm) and the same save endpoint.
 *
 * Nothing here deletes a piece or a photograph for good (D-064).
 */
class ArtworkController extends Controller
{
    /** About five screens for the whole catalog of some 150 pieces. */
    public const PER_PAGE = 30;

    /** The statuses of the list, in the order they are offered. */
    public const STATES = ArtworkListFilters::STATES;

    /** The wizard's steps; the edit form shows the same sections on one screen. */
    public const STEPS = ['photos', 'about', 'details', 'selling', 'review'];

    public function __construct(private readonly RecordSaver $saver, private readonly ArtworkForm $form) {}

    public function index(Request $request): Response
    {
        $filters = ArtworkListFilters::fromRequest($request);

        $query = $filters->pieces();
        $filters->state === 'trash'
            ? $query->latest('deleted_at')->latest('id')
            : $query->inDefaultOrder();

        $pieces = $query->with(['category', 'photographs'])->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('studio/artwork/index', [
            'pieces' => $pieces->getCollection()->map(fn (Artwork $artwork) => ArtworkSummary::forList($artwork))->values()->all(),
            'paging' => [
                'from' => $pieces->firstItem(),
                'to' => $pieces->lastItem(),
                'total' => $pieces->total(),
                'page' => $pieces->currentPage(),
                'lastPage' => $pieces->lastPage(),
                'previousUrl' => $pieces->previousPageUrl(),
                'nextUrl' => $pieces->nextPageUrl(),
            ],
            'filters' => $filters->toArray(),
            // Each count is of what that choice would show with the other
            // filters and the search as they are.
            'counts' => $filters->stateCounts(),
            'choices' => [
                'collections' => $filters->collectionChoices(),
                'subjects' => $filters->subjectChoices(),
                'purchase' => $filters->purchaseChoices(),
            ],
            // Whether there is any piece at all, the trash included: an
            // empty studio is told apart from a list filtered to nothing.
            'hasPieces' => Artwork::withTrashed()->exists(),
            // Everything in the Trash, whatever the filters: the link
            // under the list says how much is there.
            'trashCount' => Artwork::onlyTrashed()->count(),
        ]);
    }

    /**
     * "Add a piece": the wizard's first step, before there is a piece. The
     * draft is made at her first step forward (store()), so opening this
     * and leaving makes nothing.
     */
    public function create(): Response
    {
        return Inertia::render('studio/artwork/wizard', [
            'piece' => null,
            'step' => 'photos',
            ...$this->editorProps(null),
        ]);
    }

    /**
     * Makes an untitled draft and opens the wizard on it, at the step asked
     * for: the photos (she chose some, which upload once it exists) or the
     * next one.
     *
     * The wizard names the draft it means to make with `start_id`, a uuid of
     * its own, kept as the draft's `last_save_id` until its first save: the
     * same request sent again (a double click, an answer that was lost)
     * opens that draft rather than making a second. Requests on one session
     * take turns (D-111), so the second always finds the first's draft.
     */
    public function store(Request $request): RedirectResponse
    {
        $step = in_array($request->input('step'), self::STEPS, true) ? (string) $request->input('step') : 'photos';
        $startId = Str::isUuid($request->input('start_id')) ? Str::lower((string) $request->input('start_id')) : null;
        $made = $startId === null ? null : Artwork::query()->where('last_save_id', $startId)->first();

        if ($made !== null) {
            return to_route('studio.artwork.wizard', ['artwork' => $made, 'step' => $step]);
        }

        $artwork = DB::transaction(function () use ($startId): Artwork {
            $artwork = new Artwork(['title' => '']);
            $artwork->forceFill(['last_save_id' => $startId])->save();
            ActivityRecorder::record(ActivityAction::Created, $artwork, ArtworkSummary::UNTITLED);

            return $artwork;
        });

        return to_route('studio.artwork.wizard', ['artwork' => $artwork, 'step' => $step]);
    }

    /**
     * The wizard on a piece that is not on the site. A piece on the site is
     * changed in the editor, where nothing reaches the site before Save.
     */
    public function wizard(Request $request, Artwork $artwork): Response|RedirectResponse
    {
        if ($artwork->status === ListingStatus::Published) {
            return to_route('studio.artwork.edit', $artwork);
        }

        $step = in_array($request->query('step'), self::STEPS, true) ? (string) $request->query('step') : 'photos';

        return Inertia::render('studio/artwork/wizard', [
            'piece' => $this->piece($artwork),
            'step' => $step,
            ...$this->editorProps($artwork),
        ]);
    }

    public function edit(Artwork $artwork): Response
    {
        return Inertia::render('studio/artwork/edit', [
            'piece' => $this->piece($artwork),
            ...$this->editorProps($artwork),
        ]);
    }

    public function save(Request $request, Artwork $artwork): JsonResponse
    {
        return $this->saver->save($request, $artwork, $this->form);
    }

    public function publish(Request $request, Artwork $artwork): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $artwork,
            $this->form,
            fn (Artwork $artwork, int $version) => $artwork->publish(ifVersion: $version),
            requires: ValidationLevel::Publish,
            action: ActivityAction::Published,
            refusal: "The piece can't go on the site yet.",
        );
    }

    /**
     * "Take off the site": back to a draft. Its address is kept.
     */
    public function unpublish(Request $request, Artwork $artwork): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $artwork,
            $this->form,
            fn (Artwork $artwork, int $version) => $artwork->unpublish($version),
            action: ActivityAction::Unpublished,
        );
    }

    /**
     * "Hide": kept in the studio, off the site, marked Hidden.
     */
    public function archive(Request $request, Artwork $artwork): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $artwork,
            $this->form,
            fn (Artwork $artwork, int $version) => $artwork->archive($version),
            action: ActivityAction::Hidden,
        );
    }

    /**
     * "Discard changes" on a piece on the site: the editor has already put
     * the stored values back; here the photographs she added since the last
     * Save (staged, private) become removed photos, still recoverable, and
     * any replacement waiting for them is forgotten (StagedPhotos::discard).
     * The public piece is not touched. When anything changed, the version
     * moves on, so another tab still holding those photographs is told.
     */
    public function discard(Request $request, Artwork $artwork, StagedPhotos $staged): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $artwork,
            $this->form,
            fn (Artwork $artwork, int $version) => $staged->discardWaiting($artwork, $version),
        );
    }

    /**
     * Moves a piece to the trash, whatever its status; it keeps that status,
     * so restoring it puts it back exactly as it was. Its photographs are
     * untouched; their public copies are withdrawn (HasPhotographs).
     */
    public function moveToTrash(Artwork $artwork): RedirectResponse
    {
        DB::transaction(function () use ($artwork): void {
            $artwork->delete();
            ActivityRecorder::record(ActivityAction::Trashed, $artwork, $artwork->photoOwnerLabel());
        });

        return to_route('studio.artwork.index');
    }

    /**
     * Takes a piece out of the trash. Asking for one that is not in the
     * trash changes nothing.
     */
    public function restore(Artwork $artwork): RedirectResponse
    {
        if ($artwork->trashed()) {
            DB::transaction(function () use ($artwork): void {
                $artwork->restore();
                ActivityRecorder::record(ActivityAction::Restored, $artwork, $artwork->photoOwnerLabel());
            });
        }

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function piece(Artwork $artwork): array
    {
        return [
            'id' => $artwork->id,
            ...$this->saver->state($artwork, $this->form),
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function removedCategory(?Artwork $artwork): ?array
    {
        if ($artwork?->category_id === null) {
            return null;
        }

        $removed = Category::onlyTrashed()->find($artwork->category_id);

        return $removed !== null ? ['id' => $removed->id, 'name' => $removed->name] : null;
    }

    /**
     * What the editor and the wizard need besides the piece: the choices
     * and the limits, one source for each.
     *
     * @return array<string, mixed>
     */
    private function editorProps(?Artwork $artwork): array
    {
        $availability = Availability::studioChoices();

        if ($artwork?->availability === Availability::OnHold) {
            $availability[] = Availability::OnHold;
        }

        return [
            'options' => [
                'categories' => Category::query()->inOrder()->get()
                    ->map(fn (Category $category) => ['id' => $category->id, 'name' => $category->name, 'singular' => $category->singular])
                    ->values()->all(),
                // The collection the piece is in, when it has been removed
                // in Site settings: not a choice any more, but still the
                // piece's until she chooses another.
                'removedCategory' => $this->removedCategory($artwork),
                'subjects' => Subject::query()->orderBy('sort_order')->orderBy('id')->get()
                    ->map(fn (Subject $subject) => ['id' => $subject->id, 'name' => $subject->name])
                    ->values()->all(),
                'availability' => array_map(fn (Availability $choice) => ['value' => $choice->value, 'label' => $choice->label()], $availability),
                'salesMethods' => array_map(fn (SalesMethod $method) => ['value' => $method->value, 'label' => $method->label()], SalesMethod::cases()),
                'labelSuggestions' => ArtworkForm::LABEL_SUGGESTIONS,
                // For the "Featured on homepage" hint: how many the home
                // page offers, and how many public pieces she has marked.
                'featured' => [
                    'limit' => PublicCatalog::FEATURED_LIMIT,
                    'count' => app(PublicCatalog::class)->featuredCount(),
                ],
            ],
            'limits' => [
                'title' => ArtworkForm::TITLE_MAX,
                'summary' => ArtworkForm::SUMMARY_MAX,
                'year' => ArtworkForm::YEAR_MAX,
                'detail' => ArtworkForm::DETAIL_MAX,
                'description' => ArtworkForm::DESCRIPTION_MAX,
                'privateNote' => ArtworkForm::PRIVATE_NOTE_MAX,
                'photos' => ArtworkForm::PHOTOS_MAX,
                'prints' => ArtworkForm::PRINTS_MAX,
                'printLabel' => ArtworkForm::PRINT_LABEL_MAX,
                'photoLabel' => (int) config('photos.label_max', 100),
                'photoCaption' => (int) config('photos.caption_max', 200),
                'altText' => (int) config('photos.alt_text_max', 1000),
                'photoBytes' => (int) config('photos.upload.max_bytes'),
            ],
        ];
    }
}
