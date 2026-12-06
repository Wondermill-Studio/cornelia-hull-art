<?php

namespace App\Site\Views;

use BackedEnum;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * What a public page is given about one thing: a purpose-built list of
 * fields, never a model (Phase 4 plan, section 3).
 *
 * A view's public constructor properties are its fields, and nothing else
 * is sent: a field left null is left out, so a detail that is not known
 * never reaches the page as an empty label. Views nest; lists of views are
 * converted item by item.
 *
 * @implements Arrayable<string, mixed>
 */
abstract class View implements Arrayable, JsonSerializable
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $fields = [];

        foreach (get_object_vars($this) as $name => $value) {
            if ($value === null) {
                continue;
            }

            $fields[$name] = self::plain($value);
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof self => $value->toArray(),
            $value instanceof BackedEnum => $value->value,
            is_array($value) => array_map(self::plain(...), $value),
            default => $value,
        };
    }
}
