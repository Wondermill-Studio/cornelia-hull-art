<?php

namespace App\Casts;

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
 * Pictures are kept unless the cast is given `without-pictures`:
 *
 *     'body' => CleanRichText::using(pictures: false),
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class CleanRichText implements CastsAttributes
{
    public const WITHOUT_PICTURES = 'without-pictures';

    private readonly bool $pictures;

    public function __construct(string ...$options)
    {
        $this->pictures = ! in_array(self::WITHOUT_PICTURES, $options, true);
    }

    /**
     * The cast, as a model's casts() names it.
     */
    public static function using(bool $pictures = true): string
    {
        return $pictures ? self::class : self::class.':'.self::WITHOUT_PICTURES;
    }

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_string($value) ? $value : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : RichText::clean($value, $this->pictures);
    }
}
