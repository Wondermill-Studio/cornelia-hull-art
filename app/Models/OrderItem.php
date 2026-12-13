<?php

namespace App\Models;

use App\Enums\OrderItemKind;
use App\Enums\SendingState;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One line of an order: its own copy of the title, description, chosen
 * options and price, which nothing later changes (plan section 5).
 *
 * The links to what it was bought from (the piece, print size, series,
 * style, photograph) are for finding it again and may each be empty: a
 * listing that is changed or trashed afterwards changes nothing here. For
 * a print, `photograph_checksum` is the SHA-256 of the preserved source it
 * reproduces: the lasting name of the exact picture, whatever happens to
 * the photograph's row (D-176). A print is made from that source on the
 * private disk, never from a public copy.
 *
 * Each item has its own sending state and can be declined on its own
 * (D-175). `customer_note` is the buyer's, on a made-to-order item: plain
 * text, shown escaped everywhere (D-174).
 *
 * @property int $id
 * @property int $order_id
 * @property int $position
 * @property OrderItemKind $kind
 * @property int|null $artwork_id
 * @property int|null $print_option_id
 * @property int|null $series_id
 * @property int|null $series_style_id
 * @property int|null $photograph_id
 * @property string|null $photograph_checksum
 * @property string $title
 * @property string|null $description
 * @property array<int|string, mixed>|null $options
 * @property int $quantity
 * @property int $unit_price_cents
 * @property string|null $customer_note
 * @property SendingState $sending_state
 * @property Carbon|null $sent_at
 * @property Carbon|null $declined_at
 * @property int|null $declined_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read Artwork|null $artwork
 * @property-read PrintOption|null $printOption
 * @property-read Series|null $series
 * @property-read SeriesStyle|null $style
 * @property-read Photograph|null $photograph
 */
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    /** What was bought and for how much: written once. */
    public const TERMS = ['order_id', 'kind', 'title', 'description', 'options', 'quantity', 'unit_price_cents', 'photograph_checksum'];

    protected $guarded = [];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'position' => 0,
        'quantity' => 1,
        'sending_state' => 'not_yet',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'kind' => OrderItemKind::class,
            'options' => 'array',
            'position' => 'integer',
            'quantity' => 'integer',
            'unit_price_cents' => 'integer',
            'sending_state' => SendingState::class,
            'sent_at' => 'datetime',
            'declined_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (OrderItem $item): void {
            if ($item->isDirty(self::TERMS)) {
                throw new LogicException('What an order says was bought, and for how much, is never changed.');
            }
        });

        static::deleting(fn () => throw new LogicException('The lines of an order are never deleted.'));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The piece it was, also when it has since been moved to the trash.
     *
     * @return BelongsTo<Artwork, $this>
     */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class)->withTrashed();
    }

    /** @return BelongsTo<PrintOption, $this> */
    public function printOption(): BelongsTo
    {
        return $this->belongsTo(PrintOption::class);
    }

    /** @return BelongsTo<Series, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class)->withTrashed();
    }

    /** @return BelongsTo<SeriesStyle, $this> */
    public function style(): BelongsTo
    {
        return $this->belongsTo(SeriesStyle::class, 'series_style_id');
    }

    /**
     * The photograph a print reproduces, also when it has since been removed.
     *
     * @return BelongsTo<Photograph, $this>
     */
    public function photograph(): BelongsTo
    {
        return $this->belongsTo(Photograph::class)->withTrashed();
    }

    /** @return BelongsToMany<Shipment, $this> */
    public function shipments(): BelongsToMany
    {
        return $this->belongsToMany(Shipment::class, 'order_item_shipment')->withPivot('quantity');
    }

    public function lineTotalCents(): int
    {
        return $this->unit_price_cents * $this->quantity;
    }

    /** What kind of thing it is, in a few words: "Original", "Print, A4", "Made to order, Pig". */
    public function kindInWords(): string
    {
        return match ($this->kind) {
            OrderItemKind::Original => 'Original',
            OrderItemKind::Print => is_string($this->options['print_size'] ?? null) ? 'Print, '.$this->options['print_size'] : 'Print',
            // An individual commission, paid from a quote (D-171).
            OrderItemKind::MadeToOrder => $this->isCommission() ? 'Commission' : (is_string($this->options['style'] ?? null) && trim($this->options['style']) !== ''
                ? 'Made to order, '.trim($this->options['style'])
                : 'Made to order'),
        };
    }

    /**
     * The item as a sentence about one item names it, so that an original
     * and a print of the same piece in one order are never taken for each
     * other: “Heron at Dusk” (print, A4, 2 copies).
     */
    public function named(): string
    {
        // Only the first letter is lowered: a print's size ("A4") and a
        // style's name keep their capitals.
        return '“'.$this->title.'” ('.lcfirst($this->kindInWords()).($this->quantity > 1 ? ', '.$this->quantity.' copies' : '').')';
    }

    /** An individual commission, as against a piece from a series: the order's own copy says which. */
    public function isCommission(): bool
    {
        return $this->kind === OrderItemKind::MadeToOrder && ($this->options['kind'] ?? null) === 'commission';
    }

    /**
     * What Cornelia agreed to make, in her words, and her conditions:
     * only on an item paid from a quote, as the quote said them.
     *
     * @return array{description: string, conditions: string|null}|null
     */
    public function agreed(): ?array
    {
        $words = $this->options['agreed'] ?? null;
        $conditions = $this->options['conditions'] ?? null;

        return is_string($words) && trim($words) !== ''
            ? ['description' => $words, 'conditions' => is_string($conditions) && trim($conditions) !== '' ? $conditions : null]
            : null;
    }

    /** Made for the buyer after she pays, then sent. */
    public function isMadeToOrder(): bool
    {
        return $this->kind === OrderItemKind::MadeToOrder;
    }

    /** How long making it takes, in Cornelia's words as they stood when it was ordered. */
    public function leadTime(): ?string
    {
        $words = $this->options['lead_time'] ?? null;

        return is_string($words) && trim($words) !== '' ? trim($words) : null;
    }

    public function isDeclined(): bool
    {
        return $this->declined_at !== null;
    }
}
