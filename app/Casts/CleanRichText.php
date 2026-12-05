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
 * @implements CastsAttributes<string|null, string|null>
 */
final class CleanRichText implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_string($value) ? $value : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : RichText::clean($value);
    }
}
