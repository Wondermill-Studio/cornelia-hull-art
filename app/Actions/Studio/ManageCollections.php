<?php

namespace App\Actions\Studio;

use App\Enums\ActivityAction;
use App\Models\Artwork;
use App\Models\Category;
use App\Site\PublicCatalog;
use App\Support\ActivityRecorder;
use App\Support\Studio\CollectionCovers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The gallery's collections (Stones, Painted objects, ...) as Site settings
 * manages them, the way it manages subjects (ManageSubjects): add, rename,
 * move, remove and restore, each written in the activity log with the
 * collection's name.
 *
 * Nothing is deleted for good (D-064). A removed collection keeps its pieces:
 * each still points at it, stays wherever it was (on the site too, simply
 * without a collection) and is back in the collection the moment it is
 * restored. A collection's address (slug) is made once and never changes,
 * whatever it is renamed to.
 */
final class ManageCollections
{
    /** The longest a collection's name, or its word for one piece, may be. */
    public const NAME_MAX = 60;

    /**
     * The collection, removed ones included, that already has this name,
     * other than $except. Names are compared as subjects' are.
     */
    public static function withName(string $name, ?Category $except = null): ?Category
    {
        $key = ManageSubjects::key($name);

        return Category::withTrashed()->get()
            ->first(fn (Category $collection) => $collection->isNot($except) && ManageSubjects::key($collection->name) === $key);
    }

    /**
     * @param  string  $singular  What one piece of it is called ("Stone"); empty for the name itself.
     */
    public function add(string $name, string $singular = ''): Category
    {
        return DB::transaction(function () use ($name, $singular): Category {
            $name = ManageSubjects::tidy($name);
            $singular = ManageSubjects::tidy($singular);

            $collection = new Category;
            $collection->forceFill([
                'name' => $name,
                'singular' => $singular !== '' ? $singular : $name,
                // After every collection, removed ones too, so restoring one
                // never lands on another's place.
                'sort_order' => ((int) Category::withTrashed()->max('sort_order')) + 1,
            ])->save();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $collection, "Collections: added “{$collection->name}”");

            return $collection;
        });
    }

    /**
     * Changes the name, the word for one piece, or both. The address stays.
     */
    public function rename(Category $collection, string $name, string $singular = ''): void
    {
        $name = ManageSubjects::tidy($name);
        $singular = ManageSubjects::tidy($singular);
        $singular = $singular !== '' ? $singular : $name;
        $before = $collection->name;

        if ($before === $name && $collection->singular === $singular) {
            return;
        }

        DB::transaction(function () use ($collection, $name, $singular, $before): void {
            $collection->forceFill(['name' => $name, 'singular' => $singular])->save();

            ActivityRecorder::record(
                ActivityAction::SettingsChanged,
                $collection,
                $before === $name
                    ? "Collections: one piece of “{$name}” is now called “{$singular}”"
                    : "Collections: renamed “{$before}” to “{$name}”",
            );
        });
    }

    /**
     * One place up or down among the collections that are showing. At the
     * end of the list nothing changes.
     *
     * @param  'up'|'down'  $direction
     */
    public function move(Category $collection, string $direction): void
    {
        DB::transaction(function () use ($collection, $direction): void {
            $ids = Category::query()->inOrder()->lockForUpdate()->pluck('id')->all();
            $at = array_search($collection->id, $ids, true);

            if ($at === false) {
                return;
            }

            $to = (int) $at + ($direction === 'up' ? -1 : 1);

            if (! isset($ids[$to])) {
                return;
            }

            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];

            foreach ($ids as $position => $id) {
                Category::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }

            ActivityRecorder::record(ActivityAction::SettingsChanged, $collection, "Collections: moved “{$collection->name}” {$direction}");
        });
    }

    /**
     * Whether the home page shows the collection among its others (D-305).
     * The gallery, its filters and the pieces are not touched by it.
     */
    public function showOnHomePage(Category $collection, bool $shown): void
    {
        DB::transaction(function () use ($collection, $shown): void {
            $stored = Category::query()->lockForUpdate()->findOrFail($collection->id);

            if ($stored->on_home_page === $shown) {
                return;
            }

            $stored->forceFill(['on_home_page' => $shown])->save();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $stored, $shown
                ? "Collections: “{$stored->name}” is shown on the home page"
                : "Collections: “{$stored->name}” is no longer shown on the home page");
        });
    }

    /**
     * Chooses the piece that stands for the collection on the home page, or
     * with null none, which leaves it to the collection's first piece. Only
     * a piece visitors can see, in that collection, can be chosen
     * (PublicCatalog::coverChoices()). The piece itself is not changed.
     *
     * @param  int|false|null  $seen  The choice she was shown before she decided: if it is another by now, nothing is changed. False not to ask.
     * @return bool False when the choice was not the one she had seen.
     *
     * @throws ValidationException
     */
    public function chooseCover(Category $collection, ?int $pieceId, int|false|null $seen = false): bool
    {
        return DB::transaction(function () use ($collection, $pieceId, $seen): bool {
            // The piece before the collection, the order in which a piece's
            // own save takes them (pieceMoved()): so neither waits for the
            // other, and the piece is not moved away meanwhile.
            if ($pieceId !== null) {
                Artwork::withTrashed()->whereKey($pieceId)->lockForUpdate()->value('id');
            }

            $stored = Category::query()->lockForUpdate()->findOrFail($collection->id);

            if ($stored->cover_artwork_id === $pieceId) {
                return true;
            }

            if ($seen !== false && $stored->cover_artwork_id !== $seen) {
                return false;
            }

            $piece = null;

            if ($pieceId !== null) {
                $piece = app(PublicCatalog::class)->coverChoices($stored)->whereKey($pieceId)->first();

                if ($piece === null) {
                    $asked = Artwork::withTrashed()->find($pieceId);

                    throw ValidationException::withMessages(['artwork' => $asked !== null
                        ? CollectionCovers::refusal($asked, $stored)
                        : 'Choose one of the pieces in this collection.']);
                }
            }

            $stored->forceFill(['cover_artwork_id' => $piece?->id])->save();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $stored, $piece !== null
                ? "Collections: “{$piece->title}” is the cover of “{$stored->name}”"
                : "Collections: “{$stored->name}” has no chosen cover now");

            return true;
        });
    }

    /**
     * A piece has left a collection (App\Models\Artwork, at every save that
     * moves one). If it was that collection's cover, the first of the
     * pieces that may be one, by number, is set in its place (D-306); with
     * none, the collection has no chosen cover. It does not become the
     * cover again by being moved back.
     */
    public function pieceMoved(Artwork $piece, int $from): void
    {
        DB::transaction(function () use ($piece, $from): void {
            $stored = Category::withTrashed()->lockForUpdate()->find($from);

            if ($stored === null || $stored->cover_artwork_id !== $piece->id) {
                return;
            }

            $next = app(PublicCatalog::class)->coverChoices($stored)->whereKeyNot($piece->id)->orderBy('artworks.id')->first();
            $stored->forceFill(['cover_artwork_id' => $next?->id])->save();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $stored, $next !== null
                ? "Collections: “{$next->title}” is the cover of “{$stored->name}”, as its cover was moved to another collection"
                : "Collections: “{$stored->name}” has no chosen cover now, as its cover was moved to another collection");
        });
    }

    public function remove(Category $collection): void
    {
        DB::transaction(function () use ($collection): void {
            $collection->delete();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $collection, "Collections: removed “{$collection->name}”");
        });
    }

    public function restore(Category $collection): void
    {
        if (! $collection->trashed()) {
            return;
        }

        DB::transaction(function () use ($collection): void {
            $collection->restore();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $collection, "Collections: brought back “{$collection->name}”");
        });
    }
}
