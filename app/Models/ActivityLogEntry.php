<?php

namespace App\Models;

use App\Enums\ActivityAction;
use Database\Factories\ActivityLogEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One line of the activity log: who did what to which item. Entries are
 * written once through App\Support\ActivityRecorder and never edited.
 *
 * @property int $id
 * @property int|null $user_id
 * @property ActivityAction $action
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string $summary
 * @property Carbon $created_at
 * @property-read User|null $user
 */
class ActivityLogEntry extends Model
{
    /** @use HasFactory<ActivityLogEntryFactory> */
    use HasFactory;

    protected $table = 'activity_log';

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'action' => ActivityAction::class,
            'subject_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Activity log entries are never edited.'));
        static::deleting(fn () => throw new LogicException('Activity log entries are never deleted.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
