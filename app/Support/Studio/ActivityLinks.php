<?php

namespace App\Support\Studio;

use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Inquiry;
use App\Models\Order;
use App\Models\Page;
use App\Models\Series;
use App\Models\Subject;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Where the studio screen of the item an activity entry is about lives, for
 * the entries whose item still has one. Several entries are answered with one
 * query per kind of item.
 *
 * To link another kind of item, add one line to screens(): the item's kind
 * as ActivityRecorder writes it (the model's class name), the items that
 * have a screen, and how to make the address from an item's number.
 */
final class ActivityLinks
{
    /**
     * @return array<string, array{0: Closure(): Builder<covariant Model>, 1: Closure(int): string}>
     */
    private static function screens(): array
    {
        return [
            // A piece in the trash has no editor until it is restored.
            'Artwork' => [fn () => Artwork::query(), fn (int $id): string => route('studio.artwork.edit', $id)],
            // A made-to-order series; one in the trash has no editor either.
            'Series' => [fn () => Series::query(), fn (int $id): string => route('studio.series.edit', $id)],
            // A page in the trash has no editor until it is restored.
            'Page' => [fn () => Page::query(), fn (int $id): string => route('studio.pages.edit', $id)],
            // Subjects are managed on the Site settings screen, removed ones too.
            'Subject' => [fn () => Subject::withTrashed(), fn (int $id): string => route('studio.site-settings')],
            // A visitor's message. Only people who may read messages can
            // see the log, as the roles stand (App\Enums\UserRole).
            'Inquiry' => [fn () => Inquiry::query(), fn (int $id): string => route('studio.inquiries.show', $id)],
            // An order. Only people who may see orders can see the log,
            // as the roles stand.
            'Order' => [fn () => Order::query(), fn (int $id): string => route('studio.orders.show', $id)],
        ];
    }

    /**
     * @param  Collection<int, ActivityLogEntry>  $entries
     * @return array<int, string> Entry id => address, for the entries that have one.
     */
    public static function for(Collection $entries): array
    {
        $links = [];

        foreach (self::screens() as $type => [$items, $address]) {
            $forType = $entries->filter(fn (ActivityLogEntry $entry) => $entry->subject_type === $type && $entry->subject_id !== null);

            if ($forType->isEmpty()) {
                continue;
            }

            $existing = array_flip($items()->whereIn('id', $forType->pluck('subject_id')->all())->pluck('id')->all());

            foreach ($forType as $entry) {
                if (isset($existing[$entry->subject_id])) {
                    $links[$entry->id] = $address((int) $entry->subject_id);
                }
            }
        }

        return $links;
    }
}
