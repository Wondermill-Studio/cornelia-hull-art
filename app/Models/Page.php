<?php

namespace App\Models;

use App\Casts\CleanRichText;
use App\Enums\PageStatus;
use App\Models\Concerns\HasLockVersion;
use App\Models\Concerns\HasStableSlug;
use App\Models\Concerns\TrashesNeverDeletes;
use App\Models\Contracts\LockVersioned;
use Database\Factories\PageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A page of words and pictures. It has its address from the moment it is
 * created, and the address never changes. The system pages (About, Contact)
 * have fixed addresses and cannot be trashed. Public code reads pages only
 * through scopePublished().
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string|null $intro
 * @property string|null $body Rich text, cleaned on write.
 * @property string|null $meta_description
 * @property PageStatus $status
 * @property bool $is_system
 * @property int $lock_version
 * @property string|null $last_save_id The last save that changed it (App\Saving\RecordSaver).
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable(['title', 'intro', 'body', 'meta_description'])]
class Page extends Model implements LockVersioned
{
    /** @use HasFactory<PageFactory> */
    use HasFactory, HasLockVersion, HasStableSlug, TrashesNeverDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'is_system' => false,
        'lock_version' => 0,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'body' => CleanRichText::class,
            'status' => PageStatus::class,
            'is_system' => 'boolean',
            'lock_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (Page $page): void {
            if ($page->is_system) {
                throw new LogicException("The {$page->title} page is part of the site and cannot be moved to the trash.");
            }
        });
    }

    /**
     * The only way public code reads pages: on the site and not in the trash.
     *
     * @param  Builder<Page>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), PageStatus::Published)
            ->whereNull($this->qualifyColumn('deleted_at'));
    }

    public function publish(?int $ifVersion = null): static
    {
        if ($this->trashed()) {
            throw new LogicException('A page in the trash cannot be published. Restore it first.');
        }

        $this->status = PageStatus::Published;

        return $this->persist($ifVersion);
    }

    public function unpublish(?int $ifVersion = null): static
    {
        $this->status = PageStatus::Draft;

        return $this->persist($ifVersion);
    }

    private function persist(?int $ifVersion): static
    {
        $ifVersion === null ? $this->save() : $this->saveIfVersion($ifVersion);

        return $this;
    }
}
