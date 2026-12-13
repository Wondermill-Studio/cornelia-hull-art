<?php

namespace App\Models;

use Database\Factories\InquiryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A message a visitor sent through the Contact form (App\Inquiries\
 * ReceiveInquiry), perhaps about one piece. Every field was typed by a
 * stranger: it is plain text and is shown escaped everywhere, never as
 * markup. Nothing else about the visitor is stored.
 *
 * The studio marks a message answered and can take that back; nothing
 * deletes one (D-064).
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $message
 * @property int|null $artwork_id
 * @property Carbon|null $handled_at
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 * @property-read Artwork|null $artwork
 */
class Inquiry extends Model
{
    /** @use HasFactory<InquiryFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'artwork_id' => 'integer',
            'handled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Messages from visitors are never deleted.'));
    }

    /**
     * The piece asked about, also when it has since been moved to the trash.
     *
     * @return BelongsTo<Artwork, $this>
     */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class)->withTrashed();
    }

    public function isHandled(): bool
    {
        return $this->handled_at !== null;
    }

    /**
     * @param  Builder<Inquiry>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('handled_at'));
    }
}
