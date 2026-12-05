<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Page;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The studio's list of pages. Work package 9 adds editing and new pages.
 */
class PageController extends Controller
{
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
                    'title' => $page->title,
                    'status' => $page->status->value,
                    'statusLabel' => $page->status->label(),
                    'changedAgo' => $page->updated_at?->diffForHumans(),
                    'changedAt' => $page->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ]);
    }
}
