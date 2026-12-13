<?php

namespace App\Shop\Checkout;

/**
 * One thing that changed since the cart was filled, for the cart page to
 * show. When there is any, nothing was ordered and nothing is held.
 */
final readonly class LineChange
{
    /**
     * @param  int|null  $line  Which line of the submission, counted from zero; null for the shop or the shipping.
     * @param  int|null  $wasCents  The price or shipping she was shown.
     * @param  int|null  $nowCents  What it is now.
     * @param  int|null  $left  How many of a print size are left.
     */
    public function __construct(
        public ChangeKind $kind,
        public ?int $line = null,
        public ?int $artworkId = null,
        public ?int $printOptionId = null,
        public ?int $wasCents = null,
        public ?int $nowCents = null,
        public ?int $left = null,
        public ?int $seriesId = null,
    ) {}

    /**
     * @return array{kind: string, line: int|null, artwork_id: int|null, print_option_id: int|null, was_cents: int|null, now_cents: int|null, left: int|null, series_id: int|null}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'line' => $this->line,
            'artwork_id' => $this->artworkId,
            'print_option_id' => $this->printOptionId,
            'was_cents' => $this->wasCents,
            'now_cents' => $this->nowCents,
            'left' => $this->left,
            'series_id' => $this->seriesId,
        ];
    }
}
