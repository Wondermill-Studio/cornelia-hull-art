<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * A public address that is made once and never changes, so no link ever breaks.
 *
 * - uniqueSlugFor() makes a slug from a title and keeps it unique, counting
 *   trashed rows too (the database index does), and passes over addresses
 *   the model reserves (slugIsReserved()).
 * - A slug that has a value cannot be changed afterwards.
 * - By default a missing slug is filled in when the row is created. A model
 *   that makes its slug later (Artwork, on first publication) returns false
 *   from generatesSlugOnCreate().
 *
 * @mixin Model
 */
trait HasStableSlug
{
    public static function bootHasStableSlug(): void
    {
        static::creating(function (Model $model): void {
            /** @var static $model */
            if (blank($model->getAttribute('slug')) && $model->generatesSlugOnCreate()) {
                $model->setAttribute('slug', static::uniqueSlugFor((string) $model->getAttribute($model->slugSourceColumn())));
            }
        });

        static::saving(function (Model $model): void {
            if ($model->exists && $model->isDirty('slug') && $model->getOriginal('slug') !== null) {
                throw new LogicException(class_basename($model).' addresses never change once made.');
            }
        });
    }

    /**
     * A slug from the text that is not used by any row, trashed or not.
     */
    public static function uniqueSlugFor(string $text): string
    {
        $base = trim(mb_substr(Str::slug($text), 0, 100), '-');

        if ($base === '') {
            $base = Str::kebab(class_basename(static::class));
        }

        $taken = static::query()->withoutGlobalScopes()
            ->where('slug', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $base).'%')
            ->pluck('slug')
            ->all();

        $slug = $base;

        for ($suffix = 2; in_array($slug, $taken, true) || static::slugIsReserved($slug); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }

    /**
     * Whether an address is kept for something else, so a number is added
     * instead, as for an address another row has (pages: App\Support\ReservedPaths).
     */
    protected static function slugIsReserved(string $slug): bool
    {
        return false;
    }

    /**
     * The attribute the slug is made from.
     */
    protected function slugSourceColumn(): string
    {
        return 'title';
    }

    protected function generatesSlugOnCreate(): bool
    {
        return true;
    }
}
