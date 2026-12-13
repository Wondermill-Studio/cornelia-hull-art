<?php

namespace App\Enums\Concerns;

/**
 * For a state that may only change in the ways its enum lists in next().
 * The table is the enum's own; these two questions are asked of it by
 * App\Shop\StateChange, which makes every change one conditional UPDATE.
 */
trait HasTransitions
{
    public function canBecome(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    /**
     * Every state from which $to may be reached.
     *
     * @return list<self>
     */
    public static function thatCanBecome(self $to): array
    {
        return array_values(array_filter(self::cases(), fn (self $from): bool => $from->canBecome($to)));
    }
}
