<?php

namespace App\Casts;

use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use App\Support\RichText;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Rich text columns are cleaned by RichText::clean() on every write, here and
 * nowhere else, so no controller can forget. Reading returns what is stored.
 *
 * NULL stays NULL (nothing was written); anything else is stored cleaned,
 * which may be an empty string.
 *
 * Pictures by address (`img`) are kept unless the cast is given
 * `without-pictures`. With `own-photos`, pictures placed by photograph
 * number (App\Support\PictureNodes) are kept when the photograph is one of
 * this record's own and not removed; any other is removed:
 *
 *     'body' => CleanRichText::using(pictures: false, ownPhotos: true),
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class CleanRichText implements CastsAttributes
{
    public const WITHOUT_PICTURES = 'without-pictures';

    public const OWN_PHOTOS = 'own-photos';

    private readonly bool $pictures;

    private readonly bool $ownPhotos;

    public function __construct(string ...$options)
    {
        $this->pictures = ! in_array(self::WITHOUT_PICTURES, $options, true);
        $this->ownPhotos = in_array(self::OWN_PHOTOS, $options, true);
    }

    /**
     * The cast, as a model's casts() names it.
     */
    public static function using(bool $pictures = true, bool $ownPhotos = false): string
    {
        $options = array_keys(array_filter([self::WITHOUT_PICTURES => ! $pictures, self::OWN_PHOTOS => $ownPhotos]));

        return $options === [] ? self::class : self::class.':'.implode(',', $options);
    }

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_string($value) ? $value : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return RichText::clean($value, $this->pictures, $this->ownPhotos ? $this->ownPhotoIds($model) : null);
    }

    /**
     * The record's photographs that are not removed: live, or staged (a
     * picture added to a page on the site, waiting for its Save).
     *
     * @return list<int>
     */
    private function ownPhotoIds(Model $model): array
    {
        if (! $model instanceof HasPhotographs || ! $model->exists) {
            return [];
        }

        return array_values(Photograph::query()->of($model)->pluck('id')->map(intval(...))->all());
    }
}
