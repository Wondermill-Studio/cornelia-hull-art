<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Studio\ManageCollections;
use App\Http\Controllers\Controller;
use App\Models\Artwork;
use App\Models\Category;
use App\Support\Studio\CollectionCovers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The piece that stands for a collection on the home page (D-305), in
 * JSON: the pieces to choose among in Site settings, and "Make this the
 * collection's cover" in a piece's own editor.
 *
 * The editor's action is no save of the piece: it changes the collection
 * alone, so it neither waits for nor disturbs her unsaved changes, and the
 * piece's version stays as it was. It is about the piece as stored.
 */
class CollectionCoverController extends Controller
{
    public function __construct(private readonly CollectionCovers $covers) {}

    public function choices(Category $collection): JsonResponse
    {
        return response()->json(['pieces' => $this->covers->choices($collection)]);
    }

    public function show(Artwork $artwork): JsonResponse
    {
        return response()->json(['cover' => $this->covers->forPiece($artwork)]);
    }

    /**
     * Makes the piece the cover of the collection it is in. `collection`
     * and `seen` are what she was asked about: if the piece has been moved,
     * or another cover chosen, since, nothing is changed and the answer
     * (409) says how things are now.
     */
    public function update(Request $request, Artwork $artwork, ManageCollections $collections): JsonResponse
    {
        /** @var array{collection: int|string, seen: int|string|null} $data */
        $data = $request->validate([
            'collection' => ['required', 'integer'],
            'seen' => ['present', 'nullable', 'integer'],
        ]);
        $collection = Category::query()->find((int) $data['collection']);

        $done = $collection !== null
            && $artwork->category_id === $collection->id
            && $collections->chooseCover($collection, $artwork->id, $data['seen'] === null ? null : (int) $data['seen']);

        return response()->json(['cover' => $this->covers->forPiece($artwork)], $done ? 200 : 409);
    }
}
