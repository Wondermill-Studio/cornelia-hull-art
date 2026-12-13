<?php

namespace App\Actions\Studio;

use App\Enums\ActivityAction;
use App\Models\Subject;
use App\Support\ActivityRecorder;
use Illuminate\Support\Facades\DB;

/**
 * The gallery's subjects (Landscapes, Wildlife, ...) as Site settings manages
 * them: add, rename, move, remove and restore, each written in the activity
 * log with the subject's name. Nothing is deleted for good (D-064): a removed
 * subject keeps its links to pieces and comes back whole. A subject's address
 * (slug) is made once and never changes, whatever it is renamed to.
 */
final class ManageSubjects
{
    /** The longest a subject's name may be. */
    public const NAME_MAX = 60;

    /**
     * How a name is compared for "already used": case, spacing and the
     * ends do not make a different name.
     */
    public static function key(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * What is stored for a typed name: spacing tidied, tags removed.
     */
    public static function tidy(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', strip_tags($name)));
    }

    /**
     * The subject, removed ones included, that already has this name, other
     * than $except.
     */
    public static function withName(string $name, ?Subject $except = null): ?Subject
    {
        $key = self::key($name);

        return Subject::withTrashed()->get()
            ->first(fn (Subject $subject) => $subject->isNot($except) && self::key($subject->name) === $key);
    }

    public function add(string $name): Subject
    {
        return DB::transaction(function () use ($name): Subject {
            $subject = new Subject;
            $subject->forceFill([
                'name' => self::tidy($name),
                // After every subject, removed ones too, so restoring one never
                // lands on another's place.
                'sort_order' => ((int) Subject::withTrashed()->max('sort_order')) + 1,
            ])->save();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $subject, "Subjects: added “{$subject->name}”");

            return $subject;
        });
    }

    public function rename(Subject $subject, string $name): void
    {
        $name = self::tidy($name);
        $before = $subject->name;

        if ($before === $name) {
            return;
        }

        DB::transaction(function () use ($subject, $name, $before): void {
            $subject->forceFill(['name' => $name])->save();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $subject, "Subjects: renamed “{$before}” to “{$name}”");
        });
    }

    /**
     * One place up or down among the subjects that are showing. At the end of
     * the list nothing changes.
     *
     * @param  'up'|'down'  $direction
     */
    public function move(Subject $subject, string $direction): void
    {
        DB::transaction(function () use ($subject, $direction): void {
            $ids = Subject::query()->inOrder()->lockForUpdate()->pluck('id')->all();
            $at = array_search($subject->id, $ids, true);

            if ($at === false) {
                return;
            }

            $to = (int) $at + ($direction === 'up' ? -1 : 1);

            if (! isset($ids[$to])) {
                return;
            }

            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];

            foreach ($ids as $position => $id) {
                Subject::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }

            ActivityRecorder::record(ActivityAction::SettingsChanged, $subject, "Subjects: moved “{$subject->name}” {$direction}");
        });
    }

    public function remove(Subject $subject): void
    {
        DB::transaction(function () use ($subject): void {
            $subject->delete();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $subject, "Subjects: removed “{$subject->name}”");
        });
    }

    public function restore(Subject $subject): void
    {
        if (! $subject->trashed()) {
            return;
        }

        DB::transaction(function () use ($subject): void {
            $subject->restore();

            ActivityRecorder::record(ActivityAction::SettingsChanged, $subject, "Subjects: brought back “{$subject->name}”");
        });
    }
}
