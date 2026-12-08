<?php

namespace App\Shop\Orders;

use App\Enums\ReservationState;
use App\Enums\StudioPermission;
use App\Models\Artwork;
use App\Models\PrintOption;
use App\Models\Reservation;
use App\Models\User;
use App\Support\SiteSettings;

/**
 * What the shop is doing with a piece, for the piece's editor in the
 * studio (plan section 11, "Artwork: a hold is shown where availability
 * is"): whether a buyer is paying for the original or has bought it, and
 * for each print size how many were sold, how many are being paid for
 * and how many are left.
 *
 * Whoever edits artwork sees the sentences. The order itself, with its
 * number, is linked only for those who may see orders (owners and
 * administrators): an editor is told that the piece is held or sold and
 * nothing about by whom.
 *
 * Plain reads, for showing. Nothing is decided from these numbers
 * (App\Shop\PrintStock decides, under its lock).
 */
final class PieceInTheShop
{
    /**
     * @return array{original: array{state: string, text: string, order: array{number: string, url: string}|null}|null, prints: list<array<string, mixed>>, retired: list<array<string, mixed>>}
     */
    public static function of(Artwork $piece, ?User $viewer): array
    {
        $seesOrders = $viewer !== null && $viewer->holds(StudioPermission::ManageOrders);
        $hold = $piece->exists
            ? Reservation::query()->with('order')->where('artwork_id', $piece->id)->whereNull('print_option_id')->live()->first()
            : null;

        $original = $hold === null ? null : [
            'state' => $hold->state === ReservationState::Taken ? 'sold' : 'held',
            'text' => $hold->state === ReservationState::Taken
                ? 'This piece was sold through the shop, so it stays Sold.'
                : 'A buyer is paying for this piece right now, so the shop has put it on hold. It becomes Sold if they pay, and Available again if they do not.',
            'order' => $seesOrders ? ['number' => $hold->order->number, 'url' => route('studio.orders.show', $hold->order_id)] : null,
        ];

        $sizes = $piece->exists ? PrintOption::query()->where('artwork_id', $piece->id)->orderBy('sort_order')->orderBy('id')->get()->all() : [];

        /** @var array<string, int> $counted copies by "size:state" */
        $counted = [];

        if ($sizes !== []) {
            $rows = Reservation::query()
                ->whereIn('print_option_id', array_map(fn (PrintOption $size): int => $size->id, $sizes))->live()
                ->get(['print_option_id', 'state', 'quantity']);

            foreach ($rows as $row) {
                $key = $row->print_option_id.':'.$row->state->value;
                $counted[$key] = ($counted[$key] ?? 0) + $row->quantity;
            }
        }

        $count = fn (PrintOption $size, ReservationState $state): int => $counted[$size->id.':'.$state->value] ?? 0;

        // With the shop off and nothing ever ordered, there is nothing to say.
        $showCounts = $counted !== [] || app(SiteSettings::class)->shopEnabled();
        $prints = [];
        $retired = [];

        foreach ($sizes as $size) {
            $sold = $count($size, ReservationState::Taken);
            $held = $count($size, ReservationState::Held);
            $left = $size->stock === null ? null : max(0, (int) $size->stock - $sold - $held);
            $row = ['id' => $size->id, 'label' => $size->label, 'sold' => $sold, 'held' => $held, 'left' => $left, 'text' => self::counted($sold, $held, $left)];

            if ($size->is_active && $showCounts) {
                $prints[] = $row;
            }

            // Off sale, and kept because an order or a hold names it.
            if (! $size->is_active && ($sold > 0 || $held > 0)) {
                $retired[] = $row;
            }
        }

        return ['original' => $original, 'prints' => $prints, 'retired' => $retired];
    }

    /** "3 sold, 1 being paid for, 6 left." */
    public static function counted(int $sold, int $held, ?int $left): string
    {
        return $sold.' sold, '.$held.' being paid for, '.($left === null ? 'no limit' : $left.' left').'.';
    }
}
