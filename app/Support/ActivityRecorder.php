<?php

namespace App\Support;

use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Writes one row of the activity log.
 *
 * The log says who did what to which item, in a short line. It must never be
 * given passwords, tokens or page content: pass a title or a name, never the
 * text of anything. To keep a slip from becoming a leak, the summary is
 * stripped of markup, flattened to one line and cut to at most MAX_SUMMARY characters.
 */
final class ActivityRecorder
{
    public const MAX_SUMMARY = 160;

    /**
     * @param  Model|null  $subject  What it was done to.
     * @param  Authenticatable|null  $actor  Who did it; defaults to whoever is signed in, or nobody (a command, a job).
     */
    public static function record(
        ActivityAction $action,
        ?Model $subject = null,
        string $summary = '',
        ?Authenticatable $actor = null,
    ): ActivityLogEntry {
        $actor ??= Auth::user();

        return ActivityLogEntry::query()->create([
            'user_id' => $actor?->getAuthIdentifier(),
            'action' => $action,
            'subject_type' => $subject !== null ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'summary' => self::tidy($summary),
        ]);
    }

    public static function tidy(string $summary): string
    {
        $summary = trim((string) preg_replace('/\s+/u', ' ', strip_tags($summary)));

        return Str::limit($summary, self::MAX_SUMMARY - 1, '…', preserveWords: false);
    }
}
