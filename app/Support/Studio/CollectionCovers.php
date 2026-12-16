<?php

namespace App\Support\Studio;

use App\Models\Artwork;
use App\Models\Category;
use App\Site\PublicCatalog;
use App\Site\PublicPresenter;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the studio says of the pieces that stand for the collections on the
 * home page (D-305): for Site settings, where they are chosen, and for a
 * piece's own editor. Which piece stands for a collection, and which may,
 * is PublicCatalog's answer alone (covers(), coverChoices()).
 *
 * Pictures are the ones visitors are sent, at their public addresses: only
 * public pieces are shown here, and the files are served without the
 * application being asked.
 */
final class CollectionCovers
{
    public function __construct(private readonly PublicCatalog $catalog, private readonly PublicPresenter $presenter) {}

    /**
     * For each collection: `cover`, the piece that stands for it now, if it
     * has a public piece, and whether she chose it; and `asleep`, the piece
     * she chose when it cannot be shown at present, and why.
     *
     * @param  Collection<int, Category>  $collections
     * @return array<int, array{cover: array<string, mixed>|null, asleep: array{title: string, reason: string}|null}>
     */
    public function of(Collection $collections): array
    {
        $covers = $this->catalog->covers($collections);
        $collections->loadMissing('coverArtwork');
        $states = [];

        foreach ($collections as $collection) {
            $cover = $covers[$collection->id] ?? null;
            $chosen = $collection->coverArtwork;
            $isChosen = $cover !== null && $chosen !== null && $cover->is($chosen);

            $states[$collection->id] = [
                'cover' => $cover !== null ? [...$this->piece($cover), 'chosen' => $isChosen] : null,
                'asleep' => $chosen !== null && ! $isChosen
                    ? ['title' => self::title($chosen), 'reason' => self::whyNot($chosen, $collection)]
                    : null,
            ];
        }

        return $states;
    }

    /**
     * The pieces she can choose among for a collection, in the gallery's order.
     *
     * @return list<array<string, mixed>>
     */
    public function choices(Category $collection): array
    {
        return array_values($this->catalog->coverChoicesWithPictures($collection)->map($this->piece(...))->all());
    }

    /**
     * Where a piece stands with its collection's cover, for the question
     * its editor asks before changing it. `seen` is sent back with the
     * answer, so that a cover changed meanwhile is asked about again.
     *
     * @return array<string, mixed>|null Null for a piece in no collection.
     */
    public function forPiece(Artwork $piece): ?array
    {
        $collection = Category::query()->find($piece->category_id);

        if ($collection === null) {
            return null;
        }

        $state = $this->of(new Collection([$collection]))[$collection->id];
        $may = $this->catalog->coverChoices($collection)->whereKey($piece->id)->exists();

        return [
            'collection' => ['id' => $collection->id, 'name' => $collection->name],
            'on_home_page' => $collection->on_home_page,
            'is_cover' => self::isChosen($piece, $collection),
            'seen' => $collection->cover_artwork_id,
            'current' => $state['cover'],
            'asleep' => $state['asleep'],
            'refusal' => $may ? null : self::refusal($piece, $collection),
        ];
    }

    /**
     * Whether she chose the piece as the cover of the collection it is in.
     * True while it is off the site too: it is still her choice.
     */
    public static function isChosen(Artwork $piece, ?Category $collection): bool
    {
        return $collection !== null && $collection->id === $piece->category_id && $collection->cover_artwork_id === $piece->id;
    }

    /** Why a piece cannot be chosen, to say to her. */
    public static function refusal(Artwork $piece, Category $collection): string
    {
        return '“'.self::title($piece).'” '.self::whyNot($piece, $collection).', so it can’t be the cover of “'.$collection->name.'”.';
    }

    private static function whyNot(Artwork $piece, Category $collection): string
    {
        return match (true) {
            $piece->trashed() => 'is in the trash',
            $piece->category_id !== $collection->id => 'is not in this collection',
            ! $piece->isOnSite() => 'is not on the site',
            default => 'has no photo that can be shown',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function piece(Artwork $piece): array
    {
        return [
            'id' => $piece->id,
            'title' => self::title($piece),
            'picture' => $this->presenter->thumbnail($piece)?->decorative()->toArray(),
        ];
    }

    private static function title(Artwork $piece): string
    {
        return $piece->title !== '' ? $piece->title : ArtworkSummary::UNTITLED;
    }
}
