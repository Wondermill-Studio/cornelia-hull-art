<?php

namespace App\Demo;

use App\Catalog\Archive\ArchiveArtwork;
use App\Catalog\Archive\ArchivePhoto;
use App\Catalog\Archive\ArchiveReader;
use App\Catalog\Archive\CollectionMap;
use App\Catalog\Archive\ViewLabels;

/**
 * Chooses what `demo:catalog` shows from the archive: which pieces, and
 * which photographs of each. A demonstration choice throughout; the Phase 6
 * import will decide these things differently and with the owner.
 *
 * Photographs of a piece: those the ledger classes as production ready or
 * needing refinement, and the one the ledger prefers for the piece. Never
 * an archived duplicate or superseded shot, a supporting asset, or a file
 * that is not a web image. A photograph showing several pieces is used only
 * when the piece has no photograph of its own. An edited copy of a view is
 * passed over when the piece has unedited photographs. The ledger's
 * preferred photograph comes first (the cover), then production-ready
 * ones, then the rest, up to a limit that always leaves room for a reverse
 * view.
 *
 * Pieces: with a limit, a spread across the three collections and across
 * shapes (a reverse view, production-ready photographs, wide, tall, several
 * views, small), always the same ones for the same ledgers. A piece shown
 * only in a group photograph is left for `--all`.
 */
final class ArchiveSelection
{
    /** Kinds of file the site accepts, by extension; the bytes are checked later. */
    private const WEB_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** The share of a limited selection each collection gets, where it has enough pieces. */
    private const SHARES = ['stones' => 0.5, 'paintings-and-drawings' => 0.3, 'painted-objects' => 0.2];

    /** Taken in turn within a collection; '*' is any piece. */
    private const TRAITS = ['reverse', 'ready', 'wide', 'tall', 'multi', 'small', '*'];

    public function __construct(
        private readonly CollectionMap $collections,
        private readonly ViewLabels $labels,
    ) {}

    /**
     * @param  int|null  $limit  How many pieces; null for every piece that can be shown.
     * @return array{pieces: list<ArchivePiecePlan>, left_out: array<string, int>, unmapped_categories: array<string, int>}
     */
    public function choose(ArchiveReader $reader, ?int $limit, int $photosPerPiece): array
    {
        $leftOut = [];
        $unmapped = [];
        $plans = [];
        $artworks = $reader->artworks();
        ksort($artworks, SORT_NATURAL);

        foreach ($artworks as $artwork) {
            if (! $artwork->isActive()) {
                $leftOut['merged into another piece'] = ($leftOut['merged into another piece'] ?? 0) + 1;

                continue;
            }

            $collection = $this->collections->collectionFor($artwork->category);

            if ($collection === null) {
                $unmapped[$artwork->category] = ($unmapped[$artwork->category] ?? 0) + 1;
                $leftOut['category with no collection'] = ($leftOut['category with no collection'] ?? 0) + 1;

                continue;
            }

            if ($artwork->title === '') {
                $leftOut['no title'] = ($leftOut['no title'] ?? 0) + 1;

                continue;
            }

            $plan = $this->plan($reader, $artwork, $collection, max(1, $photosPerPiece));

            if ($plan->photos === []) {
                $leftOut['no photograph that can be shown'] = ($leftOut['no photograph that can be shown'] ?? 0) + 1;

                continue;
            }

            if ($limit !== null && $plan->groupOnly) {
                $leftOut['shown only in a group photograph (included with --all)'] = ($leftOut['shown only in a group photograph (included with --all)'] ?? 0) + 1;

                continue;
            }

            $plans[] = $plan;
        }

        if ($limit !== null && count($plans) > $limit) {
            $chosen = $this->spread($plans, max(0, $limit));
            $leftOut['outside the chosen subset'] = count($plans) - count($chosen);
            $plans = $chosen;
        }

        return ['pieces' => $this->withFeatured($plans), 'left_out' => $leftOut, 'unmapped_categories' => $unmapped];
    }

    private function plan(ArchiveReader $reader, ArchiveArtwork $artwork, string $collection, int $photosPerPiece): ArchivePiecePlan
    {
        $skips = [];
        $skip = function (string $reason, int $count = 1) use (&$skips): void {
            if ($count > 0) {
                $skips[$reason] = ($skips[$reason] ?? 0) + $count;
            }
        };

        $own = [];
        $shared = [];

        foreach ($reader->photographsOf($artwork->id) as $photo) {
            $preferred = $photo->id === $artwork->preferredPhotoId;

            if ($photo->isArchived()) {
                $skip('archived duplicate or superseded shot');
            } elseif ($photo->isSupportingAsset()) {
                $skip('supporting asset');
            } elseif (! in_array($photo->extension, self::WEB_EXTENSIONS, true)) {
                $skip('not a web image');
            } elseif (! $photo->isDisplayCandidate() && ! $preferred) {
                $skip('camera original, not a display photograph');
            } elseif (count($reader->artworksShownIn($photo->id)) > 1) {
                $shared[] = $photo;
            } else {
                $own[] = $photo;
            }
        }

        if ($own === []) {
            $cover = $this->preferredOf($shared, $artwork) ?? ($shared[0] ?? null);
            $skip('shows several pieces', max(0, count($shared) - 1));

            return new ArchivePiecePlan(
                $artwork,
                $collection,
                $cover === null ? [] : [new ArchivePhotoPlan($cover, $this->labels->labelFor($cover->view))],
                $cover === null ? [] : $this->traits([$cover], []),
                $skips,
                groupOnly: $cover !== null,
            );
        }

        $skip('shows several pieces', count($shared));

        // Edited copies give way to the unedited views, unless the ledger prefers one.
        $unedited = array_values(array_filter($own, fn (ArchivePhoto $photo): bool => ! $this->labels->isEditedCopy($photo->view) || $photo->id === $artwork->preferredPhotoId));

        if ($unedited !== []) {
            $skip('edited copy of another view', count($own) - count($unedited));
            $own = $unedited;
        }

        $labels = [];
        $rank = [];

        foreach ($own as $order => $photo) {
            $labels[$photo->id] = $this->labels->labelFor($photo->view);
            $rank[$photo->id] = [match (true) {
                $photo->id === $artwork->preferredPhotoId => 0,
                $photo->isProductionReady() => 1,
                $labels[$photo->id] === 'Front' => 2,
                $labels[$photo->id] === ViewLabels::REVERSE => 3,
                $labels[$photo->id] === 'Alternate view' => 5,
                default => 4,
            }, $order];
        }

        usort($own, fn (ArchivePhoto $a, ArchivePhoto $b): int => $rank[$a->id] <=> $rank[$b->id]);

        $kept = [];
        $checksums = [];
        $readyLabels = [];

        foreach ($own as $photo) {
            $label = $labels[$photo->id];

            if ($photo->sha256 !== '' && in_array($photo->sha256, $checksums, true)) {
                $skip('the same file twice');

                continue;
            }

            if (! $photo->isProductionReady() && $label !== null && in_array($label, $readyLabels, true)) {
                $skip('a production-ready photograph of the same view is used');

                continue;
            }

            $checksums[] = $photo->sha256;

            if ($photo->isProductionReady() && $label !== null) {
                $readyLabels[] = $label;
            }

            $kept[] = $photo;
        }

        if (count($kept) > $photosPerPiece) {
            $rest = array_slice($kept, $photosPerPiece);
            $kept = array_slice($kept, 0, $photosPerPiece);
            $isReverse = fn (ArchivePhoto $photo): bool => $labels[$photo->id] === ViewLabels::REVERSE;

            // Room is always kept for a reverse view: "Turn it over" needs it.
            if ($photosPerPiece > 1 && array_filter($kept, $isReverse) === [] && ($reverse = array_values(array_filter($rest, $isReverse))) !== []) {
                $kept = [...array_slice($kept, 0, -1), $reverse[0]];
            }

            $skip('more than the number of photographs taken for one piece', count($rest));
        }

        return new ArchivePiecePlan(
            $artwork,
            $collection,
            array_map(fn (ArchivePhoto $photo): ArchivePhotoPlan => new ArchivePhotoPlan($photo, $labels[$photo->id]), $kept),
            $this->traits($kept, $labels),
            $skips,
            groupOnly: false,
        );
    }

    /**
     * @param  list<ArchivePhoto>  $photos
     */
    private function preferredOf(array $photos, ArchiveArtwork $artwork): ?ArchivePhoto
    {
        foreach ($photos as $photo) {
            if ($photo->id === $artwork->preferredPhotoId) {
                return $photo;
            }
        }

        return null;
    }

    /**
     * @param  list<ArchivePhoto>  $photos  The first is the cover.
     * @param  array<string, string|null>  $labels
     * @return list<string>
     */
    private function traits(array $photos, array $labels): array
    {
        $traits = [];
        $cover = $photos[0] ?? null;

        if ($cover === null) {
            return [];
        }

        if (in_array(ViewLabels::REVERSE, $labels, true)) {
            $traits[] = 'reverse';
        }

        if (array_filter($photos, fn (ArchivePhoto $photo): bool => $photo->isProductionReady()) !== []) {
            $traits[] = 'ready';
        }

        if ($cover->width > 0 && $cover->height > 0) {
            if ($cover->width >= 1.8 * $cover->height) {
                $traits[] = 'wide';
            }

            if ($cover->height >= 1.25 * $cover->width) {
                $traits[] = 'tall';
            }

            if (max($cover->width, $cover->height) < 1200) {
                $traits[] = 'small';
            }
        }

        if (count($photos) >= 3) {
            $traits[] = 'multi';
        }

        return $traits;
    }

    /**
     * A limited selection: each collection gets its share, and within a
     * collection pieces are taken in turn for each trait, so the few with a
     * reverse view or an unusual shape are not crowded out by the many
     * ordinary ones.
     *
     * @param  list<ArchivePiecePlan>  $plans  In identifier order.
     * @return list<ArchivePiecePlan>
     */
    private function spread(array $plans, int $limit): array
    {
        $byCollection = [];

        foreach ($plans as $plan) {
            $byCollection[$plan->collection][] = $plan;
        }

        $quota = [];

        foreach ($byCollection as $collection => $available) {
            $quota[$collection] = min(count($available), (int) round($limit * (self::SHARES[$collection] ?? 0)));
        }

        // Rounding and small collections: give what is left to those with room, take back any excess.
        while (array_sum($quota) < $limit) {
            $given = false;

            foreach ($byCollection as $collection => $available) {
                if (array_sum($quota) < $limit && $quota[$collection] < count($available)) {
                    $quota[$collection]++;
                    $given = true;
                }
            }

            if (! $given) {
                break;
            }
        }

        while (array_sum($quota) > $limit) {
            arsort($quota);
            $quota[(string) array_key_first($quota)]--;
        }

        $chosen = [];

        foreach ($byCollection as $collection => $available) {
            $picked = [];

            while (count($picked) < $quota[$collection]) {
                foreach (self::TRAITS as $trait) {
                    if (count($picked) >= $quota[$collection]) {
                        break;
                    }

                    foreach ($available as $index => $plan) {
                        if (! isset($picked[$index]) && ($trait === '*' || $plan->has($trait))) {
                            $picked[$index] = $plan;

                            break;
                        }
                    }
                }
            }

            $chosen = [...$chosen, ...array_values($picked)];
        }

        usort($chosen, fn (ArchivePiecePlan $a, ArchivePiecePlan $b): int => strnatcmp($a->artwork->id, $b->artwork->id));

        return $chosen;
    }

    /**
     * Marks one piece of each collection as featured, so the home page has
     * something to lead with: the first with a production-ready photograph,
     * else the first. A demonstration choice; the archive says nothing
     * about which pieces should be featured.
     *
     * @param  list<ArchivePiecePlan>  $plans
     * @return list<ArchivePiecePlan>
     */
    private function withFeatured(array $plans): array
    {
        $featured = [];

        foreach ($plans as $index => $plan) {
            $current = $featured[$plan->collection] ?? null;

            if ($current === null || (! $plans[$current]->has('ready') && $plan->has('ready'))) {
                $featured[$plan->collection] = $index;
            }
        }

        return array_map(
            fn (ArchivePiecePlan $plan, int $index): ArchivePiecePlan => in_array($index, $featured, true) ? $plan->featured() : $plan,
            $plans,
            array_keys($plans),
        );
    }
}
