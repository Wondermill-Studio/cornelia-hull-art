<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Photos\StagedPhotos;
use App\Enums\ActivityAction;
use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Saving\PageForm;
use App\Saving\RecordSaver;
use App\Saving\ValidationLevel;
use App\Support\ActivityRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The studio's pages (work packages 5 and 9): the list and its Trash, adding
 * a page, the editor, moving a page to the trash and getting it back.
 *
 * save(), publish(), unpublish() and discard() answer the editor's save queue in JSON
 * (App\Saving\RecordSaver); they are not Inertia visits. The others are.
 *
 * Nothing here deletes a page for good (D-064). The system pages (About,
 * Contact) cannot be trashed at all.
 */
class PageController extends Controller
{
    public function __construct(private readonly RecordSaver $saver, private readonly PageForm $form) {}

    public function index(): Response
    {
        return Inertia::render('studio/pages/index', [
            // The site's own pages (About, Contact) first, then by title.
            'pages' => Page::query()
                ->orderByDesc('is_system')
                ->orderBy('title')
                ->orderBy('id')
                ->get()
                ->map(fn (Page $page) => [
                    ...$this->summary($page),
                    'changedAgo' => $page->updated_at?->diffForHumans(),
                    'changedAt' => $page->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            'trashCount' => Page::onlyTrashed()->count(),
        ]);
    }

    /**
     * Pages in the trash, most recently trashed first, each with Restore.
     */
    public function trash(): Response
    {
        return Inertia::render('studio/pages/trash', [
            'pages' => Page::onlyTrashed()
                ->latest('deleted_at')
                ->latest('id')
                ->get()
                ->map(fn (Page $page) => [
                    ...$this->summary($page),
                    'trashedAgo' => $page->deleted_at?->diffForHumans(),
                    'trashedAt' => $page->deleted_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * "Add a page": a draft with no title yet, made at once, and its editor.
     * It has no address until it is first put on the site (Page::publish()).
     */
    public function store(): RedirectResponse
    {
        $page = DB::transaction(function (): Page {
            $page = Page::query()->create(['title' => '']);
            ActivityRecorder::record(ActivityAction::Created, $page, 'Untitled page');

            return $page;
        });

        return to_route('studio.pages.edit', $page);
    }

    /**
     * Home's "Edit my About page": the About page's editor, wherever it is.
     */
    public function about(): RedirectResponse
    {
        $about = Page::query()->where('is_system', true)->where('slug', 'about')->first();

        return $about !== null
            ? to_route('studio.pages.edit', $about)
            : to_route('studio.pages.index');
    }

    public function edit(Page $page): Response
    {
        return Inertia::render('studio/pages/edit', [
            'page' => [
                'id' => $page->id,
                'isSystem' => $page->is_system,
                ...$this->saver->state($page, $this->form),
            ],
            // One source for each limit: the editor's counters use these.
            'limits' => [
                'title' => PageForm::TITLE_MAX,
                'intro' => PageForm::INTRO_MAX,
                'body' => PageForm::BODY_MAX,
                'metaDescription' => PageForm::META_DESCRIPTION_MAX,
                'altText' => (int) config('photos.alt_text_max', 1000),
                'photoBytes' => (int) config('photos.upload.max_bytes'),
            ],
        ]);
    }

    public function save(Request $request, Page $page): JsonResponse
    {
        return $this->saver->save($request, $page, $this->form);
    }

    public function publish(Request $request, Page $page): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $page,
            $this->form,
            fn (Page $page, int $version) => $page->publish($version),
            requires: ValidationLevel::Publish,
            action: ActivityAction::Published,
            refusal: "The page can't go on the site yet.",
        );
    }

    /**
     * "Discard changes" on a page on the site: the editor has already put the
     * stored text back; here the pictures she added since the last Save
     * (staged, private) become removed pictures, still recoverable. The
     * public page is not touched.
     */
    public function discard(Request $request, Page $page, StagedPhotos $staged): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $page,
            $this->form,
            fn (Page $page, int $version) => $staged->discardWaiting($page, $version),
        );
    }

    public function unpublish(Request $request, Page $page): JsonResponse
    {
        return $this->saver->transition(
            $request,
            $page,
            $this->form,
            fn (Page $page, int $version) => $page->unpublish($version),
            action: ActivityAction::Unpublished,
        );
    }

    /**
     * Moves a page to the trash, whatever its status; it keeps that status,
     * so restoring it puts it back exactly as it was. Public code never reads
     * a trashed page (Page::scopePublished()). The editor shows the undo
     * message: a message flashed in the session could be shown in another
     * tab of hers instead.
     */
    public function moveToTrash(Page $page): RedirectResponse
    {
        abort_if($page->is_system, 403, "The {$page->title} page is part of the site and cannot be moved to the trash.");

        DB::transaction(function () use ($page): void {
            $page->delete();
            ActivityRecorder::record(ActivityAction::Trashed, $page, $this->label($page));
        });

        return to_route('studio.pages.index');
    }

    /**
     * Takes a page out of the trash. Asking for a page that is not in the
     * trash changes nothing.
     */
    public function restore(Page $page): RedirectResponse
    {
        if ($page->trashed()) {
            DB::transaction(function () use ($page): void {
                $page->restore();
                ActivityRecorder::record(ActivityAction::Restored, $page, $this->label($page));
            });
        }

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Page $page): array
    {
        return [
            'id' => $page->id,
            'title' => $this->label($page),
            'hasTitle' => $page->title !== '',
            'status' => $page->status->value,
            'statusLabel' => $page->status->label(),
            'isSystem' => $page->is_system,
        ];
    }

    private function label(Page $page): string
    {
        return $page->title !== '' ? $page->title : 'Untitled page';
    }
}
