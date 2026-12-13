<?php

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Someone invited to the studio who has not joined yet (plan section 9,
 * "Accounts"). Not an account: nobody can sign in as an invitation. Create,
 * send again, cancel and accept only through App\Actions\People, which check
 * App\Policies\UserPolicy under the people lock.
 *
 * The row never holds the link's token, only its SHA-256 hash
 * (App\Security\LinkToken), and never sends the hash to the browser.
 *
 * Pending: not accepted and not cancelled. Live: pending and not expired;
 * only a live invitation's link works, and an address has at most one.
 *
 * Rows are deleted a week after their link expired (model:prune, daily), so
 * an expired invitation stays on the People screen long enough to be sent
 * again.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property UserRole $role
 * @property string|null $token_hash
 * @property int|null $invited_by
 * @property Carbon $sent_at
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property int|null $user_id
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User|null $inviter
 */
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use HasFactory, Prunable;

    /** How long a link works. */
    public const HOURS = 72;

    /** How long an expired invitation is kept, to be sent again. */
    public const KEEP_DAYS_AFTER_EXPIRY = 7;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->cancelled_at === null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('accepted_at')->whereNull('cancelled_at');
    }

    /**
     * Pending and unexpired: the link works, if nothing else stops it.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->pending()->whereNotNull('token_hash')->where('expires_at', '>', now());
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()->where('expires_at', '<=', now()->subDays(self::KEEP_DAYS_AFTER_EXPIRY));
    }
}
