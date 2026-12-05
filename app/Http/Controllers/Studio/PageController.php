<?php

namespace App\Http\Controllers\Studio;

use App\Enums\ActivityAction;
use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Saving\PageForm;
use App\Saving\RecordSaver;
use App\Saving\ValidationLevel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The studio's pages: the list, and the editor of a page's title and
 * introduction (work package 5, which proves the save mechanism on it).
 * Work package 9 adds the body, pictures and new pages.
 *
 * save(), publish() and unpublish() answer the editor's save queue in JSON
 * (App\Saving\RecordSaver); they are not Inertia visits.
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
                    'id' => $page->id,
                    'title' => $page->title !== '' ? $page->title : 'Untitled page',
                    'hasTitle' => $page->title !== '',
                    'status' => $page->status->value,
                    'statusLabel' => $page->status->label(),
                    'changedAgo' => $page->updated_at?->diffForHumans(),
                    'changedAt' => $page->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function edit(Page $page): Response
    {
        return Inertia::render('studio/pages/edit', [
            'page' => [
                'id' => $page->id,
                'isSystem' => $page->is_system,
                ...$this->saver->state($page, $this->form),
            ],
            'limits' => [
                'title' => PageForm::TITLE_MAX,
                'intro' => PageForm::INTRO_MAX,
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
}
