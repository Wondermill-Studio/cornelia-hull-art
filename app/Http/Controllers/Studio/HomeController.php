<?php

namespace App\Http\Controllers\Studio;

use App\Enums\ListingStatus;
use App\Enums\StudioPermission;
use App\Http\Controllers\Controller;
use App\Models\Artwork;
use App\Models\Inquiry;
use App\Models\User;
use App\Support\Studio\ArtworkSummary;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Studio Home: a greeting, what needs attention and the big actions.
 */
class HomeController extends Controller
{
    /** How many drafts Home lists; the rest are counted. */
    public const DRAFTS_SHOWN = 5;

    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('studio/home', [
            // Only for people who may work on artwork; null hides the section.
            'drafts' => $user instanceof User && $user->holds(StudioPermission::ManageArtwork)
                ? $this->drafts()
                : null,
            // Only for people who may read visitors' messages; null hides it.
            'messages' => $user instanceof User && $user->holds(StudioPermission::ManageInquiries)
                ? ['waiting' => Inquiry::query()->waiting()->count()]
                : null,
        ]);
    }

    /**
     * Draft pieces, most recently changed first.
     *
     * @return array{count: int, recent: array<int, array<string, mixed>>}
     */
    private function drafts(): array
    {
        $drafts = Artwork::query()->where('status', ListingStatus::Draft);

        return [
            'count' => (clone $drafts)->count(),
            'recent' => $drafts
                ->latest('updated_at')
                ->latest('id')
                ->limit(self::DRAFTS_SHOWN)
                ->get()
                ->map(fn (Artwork $artwork) => ArtworkSummary::from($artwork))
                ->values()
                ->all(),
        ];
    }
}
