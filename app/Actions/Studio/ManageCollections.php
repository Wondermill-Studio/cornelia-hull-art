<?php

namespace App\Actions\Studio;

use App\Enums\ActivityAction;
use App\Models\Category;
use App\Support\ActivityRecorder;
use Illuminate\Support\Facades\DB;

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
