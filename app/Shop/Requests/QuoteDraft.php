<?php

namespace App\Shop\Requests;

use App\Enums\RequestKind;
use App\Enums\SettingKey;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Saving\ArtworkForm;
use App\Shop\MadeToOrder\SeriesOffer;
use App\Support\SiteSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The quote Cornelia is writing for a request, before she sends it (plan
 * section 9, step 3): what will be made, the price, the shipping, how
 * long it takes, her conditions, and until when it can be paid.
 *
 * A draft is hers to change as often as she likes and is kept on the
 * request (`requests.draft`). Nobody outside the studio ever sees it.
 * "Send to the buyer" writes a Quote from it, once
 * (App\Shop\Requests\Quotes::send()), and from then on what the buyer was
 * sent never changes: a different offer is a new draft and a new quote.
 *
 * It may be saved unfinished (no price yet, say). complete() says what is
 * still missing before it can be sent.
 */
final readonly class QuoteDraft
{
    public const TITLE_MAX = 150;

    public const DESCRIPTION_MAX = 3000;

    public const CONDITIONS_MAX = 2000;

    public const LEAD_TIME_MAX = 200;

    private const NOT_A_PRICE = 'The price must be a number, such as 180 or 85.50.';

    private const NOT_SHIPPING = 'Shipping must be a number, such as 15 or 12.50. Use 0 for none.';

    public function __construct(
        public ?string $title,
        public ?string $description,
        public ?int $priceCents,
        public ?int $shippingCents,
        public ?string $leadTime,
        public ?string $conditions,
        public ?string $validUntil,
    ) {}

    /** The draft kept on a request, or null when she has not started one. */
    public static function of(PieceRequest $request): ?self
    {
        $draft = $request->draft;

        if (! is_array($draft)) {
            return null;
        }

        $text = fn (string $key): ?string => is_string($draft[$key] ?? null) && $draft[$key] !== '' ? $draft[$key] : null;
        $cents = fn (string $key): ?int => is_int($draft[$key] ?? null) ? $draft[$key] : null;

        return new self($text('title'), $text('description'), $cents('price_cents'), $cents('shipping_cents'), $text('lead_time'), $text('conditions'), $text('valid_until'));
    }

    /**
     * What the quote's form starts with when she has written nothing yet,
     * from what was asked for: the series, the style and how many, with
     * the series' price for that many when it has one; the site's flat
     * shipping rate; the series' lead time; and the usual number of days.
     * A suggestion only: every part is hers to change.
     */
    public static function suggestedFor(PieceRequest $request, SiteSettings $settings): self
    {
        $chosen = $request->chosen ?? [];
        $series = is_string($chosen['series'] ?? null) ? trim($chosen['series']) : '';
        $style = is_string($chosen['style'] ?? null) ? trim($chosen['style']) : '';
        $unit = is_int($chosen['price_cents'] ?? null) ? $chosen['price_cents'] : null;

        if ($request->kind === RequestKind::Series) {
            $what = trim($series.($style !== '' ? ', '.$style : ''));
            $description = ($request->quantity > 1 ? $request->quantity.' × ' : '').($what !== '' ? $what : 'A made-to-order piece').', made by hand to order.';
        } else {
            $subject = is_string($request->answers['subject'] ?? null) ? trim($request->answers['subject']) : '';
            $piece = is_string($request->answers['piece'] ?? null) ? trim($request->answers['piece']) : '';
            $description = $piece !== '' && $piece !== CommissionForm::PIECES['other'] ? $piece.($subject !== '' ? ': '.$subject : '').'.' : null;
        }

        return new self(
            title: $request->kind === RequestKind::Series ? ($series !== '' ? $series : null) : null,
            description: $description,
            priceCents: $unit !== null ? $unit * $request->quantity : null,
            shippingCents: $settings->shippingFlatCents(),
            leadTime: is_string($chosen['lead_time'] ?? null) && trim($chosen['lead_time']) !== '' ? trim($chosen['lead_time']) : null,
            conditions: null,
            validUntil: self::defaultValidUntil()->toDateString(),
        );
    }

    /** The last day a quote sent today can be paid, unless she chooses another. */
    public static function defaultValidUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDays((int) config('shop.quotes.valid_days', 14))->startOfDay();
    }

    /**
     * A draft from what the studio's form sent. Anything may be left
     * empty; what is there must be right.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public static function fromInput(array $input): self
    {
        $price = function (string $attribute, mixed $value, \Closure $fail): void {
            $cents = ArtworkForm::cents($value);

            if ($cents === null) {
                $fail(is_string($value) && preg_match('/^\s*\$?\s*\d+,\d{1,2}\s*$/', $value) === 1 ? 'Use a point before the cents, such as 12.50.' : ($attribute === 'price' ? self::NOT_A_PRICE : self::NOT_SHIPPING));
            } elseif ($attribute === 'price' && ($cents < 100 || $cents > ArtworkForm::PRICE_MAX_DOLLARS * 100)) {
                $fail('The price must be at least 1 and at most '.number_format(ArtworkForm::PRICE_MAX_DOLLARS).'.');
            } elseif ($attribute === 'shipping' && $cents > SettingKey::SHIPPING_MAX_CENTS) {
                $fail('Shipping must be '.number_format(intdiv(SettingKey::SHIPPING_MAX_CENTS, 100)).' or less.');
            }
        };

        $latest = CarbonImmutable::now()->addDays((int) config('shop.quotes.max_valid_days', 90))->startOfDay();

        $data = Validator::make($input, [
            'title' => ['nullable', 'string', 'max:'.self::TITLE_MAX],
            'description' => ['nullable', 'string', 'max:'.self::DESCRIPTION_MAX],
            'price' => ['nullable', 'string', 'max:20', $price],
            'shipping' => ['nullable', 'string', 'max:20', $price],
            'lead_time' => ['nullable', 'string', 'max:'.self::LEAD_TIME_MAX],
            'conditions' => ['nullable', 'string', 'max:'.self::CONDITIONS_MAX],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after:today', 'before_or_equal:'.$latest->toDateString()],
        ], [
            'title.max' => 'The title is too long. Use at most '.self::TITLE_MAX.' characters.',
            'description.max' => 'The description is too long. Use at most '.self::DESCRIPTION_MAX.' characters.',
            'price.string' => self::NOT_A_PRICE,
            'price.max' => self::NOT_A_PRICE,
            'shipping.string' => self::NOT_SHIPPING,
            'shipping.max' => self::NOT_SHIPPING,
            'lead_time.max' => 'That is too long. Use at most '.self::LEAD_TIME_MAX.' characters.',
            'conditions.max' => 'That is too long. Use at most '.self::CONDITIONS_MAX.' characters.',
            'valid_until.date_format' => 'Choose the last day the quote can be paid.',
            'valid_until.after' => 'The last day to pay must be tomorrow or later.',
            'valid_until.before_or_equal' => 'The last day to pay can be at most '.(int) config('shop.quotes.max_valid_days', 90).' days from now.',
        ])->validate();

        $line = fn (string $key): ?string => RequestText::tidyLine($data[$key] ?? null);

        return new self(
            title: $line('title'),
            description: RequestText::tidy($data['description'] ?? null),
            priceCents: ArtworkForm::cents($data['price'] ?? null),
            shippingCents: ArtworkForm::cents($data['shipping'] ?? null),
            leadTime: $line('lead_time'),
            conditions: RequestText::tidy($data['conditions'] ?? null),
            validUntil: is_string($data['valid_until'] ?? null) ? $data['valid_until'] : null,
        );
    }

    /**
     * What stands in the way of sending it, each as a sentence under the
     * field it is about. Empty: it can be sent.
     *
     * @return array<string, string>
     */
    public function missing(): array
    {
        $until = $this->validUntilMoment();

        return array_filter([
            'title' => $this->title === null ? 'Give the quote a title: what the piece is called on the buyer’s order.' : null,
            'description' => $this->description === null ? 'Describe what you will make.' : null,
            'price' => $this->priceCents === null ? 'Give the price.' : null,
            'shipping' => $this->shippingCents === null ? 'Give the shipping. Use 0 for none.' : null,
            'valid_until' => match (true) {
                $until === null => 'Choose the last day the quote can be paid.',
                ! $until->isFuture() => 'The last day to pay has passed. Choose a later day.',
                default => null,
            },
        ]);
    }

    /**
     * When a quote with this last day stops being payable, or null when
     * no day is set: noon (UTC) of the day after, so that the day she
     * named lasts to its end for a buyer anywhere in the United States
     * (Quote::lastDay() gives the day back).
     */
    public function validUntilMoment(): ?CarbonImmutable
    {
        if ($this->validUntil === null) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $this->validUntil, 'UTC')?->addDay()->addHours(Quote::HOURS_PAST_THE_LAST_DAY);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * As it is kept on the request.
     *
     * @return array<string, int|string|null>
     */
    public function toStoredArray(): array
    {
        return [
            'title' => $this->title,
            'description' => $this->description,
            'price_cents' => $this->priceCents,
            'shipping_cents' => $this->shippingCents,
            'lead_time' => $this->leadTime,
            'conditions' => $this->conditions,
            'valid_until' => $this->validUntil,
        ];
    }

    /**
     * As the studio's form shows it.
     *
     * @return array<string, string>
     */
    public function toForm(): array
    {
        return [
            'title' => (string) $this->title,
            'description' => (string) $this->description,
            'price' => ArtworkForm::dollars($this->priceCents),
            'shipping' => ArtworkForm::dollars($this->shippingCents),
            'lead_time' => (string) $this->leadTime,
            'conditions' => (string) $this->conditions,
            'valid_until' => (string) $this->validUntil,
        ];
    }

    /** "Made to order, Sheep" for a piece from a series; "Commission" for a commission: the line under the title, as the order keeps it. */
    public static function kindLine(PieceRequest $request): string
    {
        return $request->kind === RequestKind::Commission
            ? 'Commission'
            : SeriesOffer::describe(is_string($request->chosen['style'] ?? null) ? $request->chosen['style'] : null);
    }
}
