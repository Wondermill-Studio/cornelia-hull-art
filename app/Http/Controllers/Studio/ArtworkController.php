<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Artwork;
use App\Support\Studio\ArtworkSummary;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The studio's list of pieces. Work package 7 adds search, Add a piece,
 * editing and Trash.
 */
class ArtworkController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('studio/artwork/index', [
            'pieces' => Artwork::query()
                ->inDefaultOrder()
                ->get()
                ->map(fn (Artwork $artwork) => ArtworkSummary::from($artwork))
                ->values()
                ->all(),
        ]);
    }
}
