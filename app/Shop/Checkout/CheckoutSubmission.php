<?php

namespace App\Shop\Checkout;

use App\Enums\OrderOrigin;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One press of "Pay": what is to be bought, and the submission key of the
 * form that asked (plan section 5, "Starting").
 *
 * The key is made when the form is shown and sent with it. The same key
 * sent again (a double press, a retry, the Back button) finds the same
 * order and goes on from wherever that order is; what else the second
 * submission says is not read. A new attempt after one that ended is a new
 * form with a new key.
 *
 * Malformed input is the caller's mistake, not a visitor's bad luck, and
 * is refused here with an exception: no key, no lines, too many lines, the
 * same original or the same print size on two lines.
 */
final readonly class CheckoutSubmission
{
    public const MAX_LINES = 50;

    /** @var list<LineRequest> */
    public array $lines;

    public string $key;

    /**
     * @param  string  $key  A UUID, made with the form.
     * @param  list<LineRequest>  $lines
     * @param  int|null  $shownShippingCents  The shipping the visitor was shown; compared like a price. Left out, it is not.
     * @param  string|null  $customerEmail  Known beforehand only for a quote; a cart's buyer gives hers on the gateway's page.
     * @param  int|null  $shippingCents  The shipping, when it was settled beforehand: a quote's own, which is part of what was agreed. Null: the site's flat rate as it stands when the order is written.
     * @param  string|null  $source  Which visitor this comes from, for the limits on holding without paying (`shop.holds`): any text that is the same for the same visitor and different for another, such as a name kept in her session. Only an HMAC of it is stored. Null: no limit by visitor applies (a quote).
     * @param  string|null  $address  The network address it comes from, for the same limits: a visitor's name lives in a cookie she can throw away, her address she cannot change so cheaply. Only a keyed HMAC of it is stored. Null: no limit by address applies (a quote).
     */
    public function __construct(
        string $key,
        array $lines,
        public OrderOrigin $origin = OrderOrigin::Cart,
        public ?int $shownShippingCents = null,
        public ?int $quoteId = null,
        public ?string $customerEmail = null,
        public ?string $source = null,
        public ?int $shippingCents = null,
        public ?string $address = null,
    ) {
        if (! Str::isUuid($key)) {
            throw new InvalidArgumentException('A checkout is started with the submission key of its form.');
        }

        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw new InvalidArgumentException('An order has at least one line and at most '.self::MAX_LINES.'.');
        }

        $originals = array_filter(array_map(fn (LineRequest $line): ?int => $line->artworkId, $lines));
        $prints = array_filter(array_map(fn (LineRequest $line): ?int => $line->printOptionId, $lines));

        if (count($originals) !== count(array_unique($originals)) || count($prints) !== count(array_unique($prints))) {
            throw new InvalidArgumentException('An original, or a print size, is on one line of an order.');
        }

        if (($origin === OrderOrigin::Quote) !== ($quoteId !== null)) {
            throw new InvalidArgumentException('An order from a quote names its quote, and no other order does.');
        }

        if ($shippingCents !== null && ($shippingCents < 0 || $origin !== OrderOrigin::Quote)) {
            throw new InvalidArgumentException('Only a quote settles its shipping beforehand.');
        }

        $this->key = Str::lower($key);
        $this->lines = $lines;
    }
}
