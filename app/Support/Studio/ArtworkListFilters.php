<?php

namespace App\Support\Studio;

use App\Catalog\PurchaseFilter;
use App\Enums\ListingStatus;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * What the studio's Artwork list is narrowed to: a publication status (or
 * the Trash), a collection, a subject, a purchasing filter and words of a
 * title. They combine, and each is named in the address as the gallery
 * names it (`collection` and `subject` by their address, `purchase`), with
 * `state` and `search` as the list has always had.
 *
 * The studio is forgiving: a value that names nothing (a mistyped address,
 * a collection or subject since removed) is the filter left out, never an
 * error.
 *
 * The status is not a second model: draft, published and archived are the
 * piece's own status (ListingStatus) and Trash is its soft deletion. The
 * Trash stays a place of its own: only "trash" shows trashed pieces, and
 * every other status leaves them out.
 */
final readonly class ArtworkListFilters
{
    /** The statuses of the list, in the order they are offered. */
    public const STATES = ['all', 'draft', 'published', 'archived', 'trash'];

    private function __construct(
        public string $state,
        public ?Category $collection,
        public ?Subject $subject,
        public PurchaseFilter $purchase,
        public string $search,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $state = $request->query('state');
        $collection = $request->query('collection');
        $subject = $request->query('subject');

        return new self(
            state: in_array($state, self::STATES, true) ? (string) $state : 'all',
            // Removed collections and subjects are not offered, so they are
            // not found here either (the soft-deleting scope).
            collection: is_string($collection) && $collection !== '' ? Category::query()->where('slug', $collection)->first() : null,
            subject: is_string($subject) && $subject !== '' ? Subject::query()->where('slug', $subject)->first() : null,
            purchase: PurchaseFilter::fromQuery($request->query('purchase')) ?? PurchaseFilter::All,
            search: Str::limit(trim((string) $request->string('search')), 100, ''),
        );
    }

    /**
     * The pieces these filters leave, unordered. Name one filter in $without
     * to leave it out: what its own choices are counted over.
     *
     * @param  'state'|'collection'|'subject'|'purchase'|null  $without
     * @return Builder<Artwork>
     */
    public function pieces(?string $without = null): Builder
    {
        $query = $this->state === 'trash' && $without !== 'state' ? Artwork::onlyTrashed() : Artwork::query();

        if ($without !== 'state' && ! in_array($this->state, ['all', 'trash'], true)) {
            $query->where('artworks.status', $this->state);
        }

        if ($without !== 'collection' && $this->collection !== null) {
            $query->where('artworks.category_id', $this->collection->id);
        }

        if ($without !== 'subject' && $this->subject !== null) {
            $subject = $this->subject;
            $query->whereHas('subjects', fn (Builder $subjects) => $subjects->whereKey($subject->id));
        }

        if ($without !== 'purchase') {
            $this->purchase->apply($query);
        }

        if ($this->search !== '') {
            $query->where('artworks.title', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $this->search).'%');
        }

        return $query;
    }

    /**
     * How many pieces each status would show, within the other filters.
     *
     * @return array{all: int, draft: int, published: int, archived: int, trash: int}
     */
    public function stateCounts(): array
    {
        $counts = $this->pieces(without: 'state')->toBase()
            ->selectRaw('artworks.status as status, count(*) as total')
            ->groupBy('artworks.status')
            ->pluck('total', 'status');

        return [
            'all' => (int) $counts->sum(),
            'draft' => (int) ($counts[ListingStatus::Draft->value] ?? 0),
            'published' => (int) ($counts[ListingStatus::Published->value] ?? 0),
            'archived' => (int) ($counts[ListingStatus::Archived->value] ?? 0),
            'trash' => $this->pieces(without: 'state')->onlyTrashed()->count(),
        ];
    }

    /**
     * The collections in Site settings' order, each with how many pieces it
     * would show within the other filters, after "All".
     *
     * @return list<array{value: string, label: string, count: int}>
     */
    public function collectionChoices(): array
    {
        $base = $this->pieces(without: 'collection');
        $counts = (clone $base)->toBase()
            ->selectRaw('artworks.category_id as collection, count(*) as total')
            ->groupBy('artworks.category_id')
            ->pluck('total', 'collection');

        return [
            ['value' => 'all', 'label' => 'All', 'count' => $base->count()],
            ...Category::query()->inOrder()->get()
                ->map(fn (Category $collection): array => ['value' => $collection->slug, 'label' => $collection->name, 'count' => (int) ($counts[$collection->id] ?? 0)])
                ->values()->all(),
        ];
    }

    /**
     * The subjects in Site settings' order, counted the same way.
     *
     * @return list<array{value: string, label: string, count: int}>
     */
    public function subjectChoices(): array
    {
        $base = $this->pieces(without: 'subject');
        $counts = (clone $base)->toBase()
            ->join('artwork_subject', 'artwork_subject.artwork_id', '=', 'artworks.id')
            ->selectRaw('artwork_subject.subject_id as subject, count(*) as total')
            ->groupBy('artwork_subject.subject_id')
            ->pluck('total', 'subject');

        return [
            ['value' => 'all', 'label' => 'All', 'count' => $base->count()],
            ...Subject::query()->inOrder()->get()
                ->map(fn (Subject $subject): array => ['value' => $subject->slug, 'label' => $subject->name, 'count' => (int) ($counts[$subject->id] ?? 0)])
                ->values()->all(),
        ];
    }

    /**
     * All, For sale and Has prints (PurchaseFilter, as in the gallery), each
     * counted within the other filters. Here they do not depend on the shop
     * being on: they say what a piece offers, not what a visitor may buy now.
     *
     * @return list<array{value: string, label: string, count: int}>
     */
    public function purchaseChoices(): array
    {
        return array_map(fn (PurchaseFilter $choice): array => [
            'value' => $choice->value,
            'label' => $choice->label(),
            'count' => $choice->apply($this->pieces(without: 'purchase'))->count(),
        ], PurchaseFilter::cases());
    }

    /**
     * As the screen is told what is chosen.
     *
     * @return array{state: string, collection: string|null, subject: string|null, purchase: string, search: string}
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'collection' => $this->collection?->slug,
            'subject' => $this->subject?->slug,
            'purchase' => $this->purchase->value,
            'search' => $this->search,
        ];
    }
}
