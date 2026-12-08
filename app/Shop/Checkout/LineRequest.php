<?php

namespace App\Shop\Checkout;

use App\Enums\OrderItemKind;
use InvalidArgumentException;

/**
 * One thing somebody asks to buy, as StartCheckout takes it from any
 * source: a cart today, a quote later (D-178).
 *
 * For an original or a print the line names the listing and nothing more
 * is believed: the title, the price and whether it can be had are read
 * again from the database when the order is written. `shownPriceCents` is
 * the price the visitor was looking at when she pressed the button; if the
 * price is no longer that, nothing is ordered and she is shown the new one
 * (plan section 7). Left out, the price is not compared.
 *
 * A made-to-order line holds no stock, and comes in two ways. From a
 * series that is bought directly (fromSeries()), it names the series and
 * the style and is read again like the others. From a quote (work package
 * 7; madeToOrder()), its terms were settled by Cornelia and are given
 * here as they are.
 */
final readonly class LineRequest
{
    public const MAX_QUANTITY = 99;

    /**
     * @param  array<int|string, mixed>|null  $options
     */
    private function __construct(
        public OrderItemKind $kind,
        public int $quantity = 1,
        public ?int $artworkId = null,
        public ?int $printOptionId = null,
        public ?int $shownPriceCents = null,
        public ?string $title = null,
        public ?string $description = null,
        public ?array $options = null,
        public ?int $unitPriceCents = null,
        public ?int $seriesId = null,
        public ?int $seriesStyleId = null,
        public ?string $customerNote = null,
        public bool $fromSeries = false,
    ) {
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new InvalidArgumentException('A line is for at least one and at most '.self::MAX_QUANTITY.'.');
        }

        if ($shownPriceCents !== null && $shownPriceCents < 0) {
            throw new InvalidArgumentException('A price cannot be negative.');
        }
    }

    /** The original of a piece: one, always. */
    public static function original(int $artworkId, ?int $shownPriceCents = null): self
    {
        return new self(OrderItemKind::Original, artworkId: $artworkId, shownPriceCents: $shownPriceCents);
    }

    /** Some prints of one size. */
    public static function print(int $printOptionId, int $quantity = 1, ?int $shownPriceCents = null): self
    {
        return new self(OrderItemKind::Print, quantity: $quantity, printOptionId: $printOptionId, shownPriceCents: $shownPriceCents);
    }

    /**
     * One or more of a piece from a made-to-order series that is bought
     * directly, in a style: named like an original or a print, and nothing
     * more is believed. The series, the style, the price and whether it
     * can be had this way are read again when the order is written, and
     * the note is checked again (App\Shop\MadeToOrder\SeriesOffer).
     */
    public static function fromSeries(int $seriesId, ?int $seriesStyleId = null, int $quantity = 1, ?int $shownPriceCents = null, ?string $customerNote = null): self
    {
        return new self(
            OrderItemKind::MadeToOrder,
            quantity: $quantity,
            shownPriceCents: $shownPriceCents,
            seriesId: $seriesId,
            seriesStyleId: $seriesStyleId,
            customerNote: $customerNote,
            fromSeries: true,
        );
    }

    /**
     * Something to be made, on terms already settled by the caller.
     *
     * @param  array<int|string, mixed>|null  $options  What was chosen, as the order is to keep it.
     * @param  string|null  $customerNote  The buyer's own words: plain text, shown escaped everywhere (D-174).
     */
    public static function madeToOrder(
        string $title,
        int $unitPriceCents,
        int $quantity = 1,
        ?string $description = null,
        ?array $options = null,
        ?int $seriesId = null,
        ?int $seriesStyleId = null,
        ?string $customerNote = null,
    ): self {
        if (trim($title) === '' || $unitPriceCents < 1) {
            throw new InvalidArgumentException('Something made to order has a title and a price.');
        }

        return new self(
            OrderItemKind::MadeToOrder,
            quantity: $quantity,
            title: trim($title),
            description: $description,
            options: $options,
            unitPriceCents: $unitPriceCents,
            seriesId: $seriesId,
            seriesStyleId: $seriesStyleId,
            customerNote: $customerNote,
        );
    }
}
