<?php

namespace App\Models;

use App\Casts\CleanRichText;
use App\Enums\PageStatus;
use App\Enums\StudioPermission;
use App\Models\Concerns\HasLockVersion;
use App\Models\Concerns\HasPhotographs;
use App\Models\Concerns\HasStableSlug;
use App\Models\Concerns\TrashesNeverDeletes;
use App\Models\Contracts\HasPhotographs as PhotoOwner;
use App\Support\ReservedPaths;
use Database\Factories\PageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A page of words and pictures. Pictures are its own photographs, placed in
 * the main text by number (App\Support\PictureNodes); a photograph the
 * saved text no longer places is a removed one (App\Saving\PageForm), and
 * only one the saved text places can be public (PhotoPublisher).
 *
 * A new page gets its address (`slug`) when it is first put on the site,
 * made from its title then, and the address never changes afterwards, even when the page is taken
 * off the site and put back. Until then it has none, so an untitled draft
 * never takes an address it will not keep. The system pages (About, Contact)
 * are made with fixed addresses and cannot be trashed. Public code reads
 * pages only through scopePublished().
 *
 * @property int $id
 * @property string $title
 * @property string|null $slug NULL until first published; never changes once made.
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
 * @property-read Collection<int, Photograph> $photographs Not removed, in order.
 */
#[Fillable(['title', 'intro', 'body', 'meta_description'])]
class Page extends Model implements PhotoOwner
{
    /** @use HasFactory<PageFactory> */
    use HasFactory, HasLockVersion, HasPhotographs, HasStableSlug, TrashesNeverDeletes;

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
            // Pictures only by photograph number, and only its own
            // (App\Support\PictureNodes); never by address.
            'body' => CleanRichText::using(pictures: false, ownPhotos: true),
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

    public function photoPermission(): StudioPermission
    {
        return StudioPermission::ManagePages;
    }

    public function isOnSite(): bool
    {
        return $this->status === PageStatus::Published && ! $this->trashed();
    }

    public function photoOwnerKind(): string
    {
        return 'page';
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

    /**
     * Puts the page on the site. The first time, it also gets its address,
     * made from the title now and unique. Checking that the page is complete
     * enough to publish is the caller's job (App\Saving\PageForm).
     */
    public function publish(?int $ifVersion = null): static
    {
        if ($this->trashed()) {
            throw new LogicException('A page in the trash cannot be published. Restore it first.');
        }

        if ($this->slug === null) {
            $this->slug = static::uniqueSlugFor($this->title);
        }

        $this->status = PageStatus::Published;

        return $this->persist($ifVersion);
    }

    public function unpublish(?int $ifVersion = null): static
    {
        $this->status = PageStatus::Draft;

        return $this->persist($ifVersion);
    }

    /**
     * A page is served at `/{slug}`, beside the site's own addresses: a page
     * called "Studio" becomes `studio-2`, never `studio`.
     */
    protected static function slugIsReserved(string $slug): bool
    {
        return ReservedPaths::contains($slug);
    }

    /**
     * New pages get their address on first publication, not when made.
     */
    protected function generatesSlugOnCreate(): bool
    {
        return false;
    }

    private function persist(?int $ifVersion): static
    {
        $ifVersion === null ? $this->save() : $this->saveIfVersion($ifVersion);

        return $this;
    }
}
