<?php

namespace App\Shop;

use App\Enums\SettingKey;
use App\Support\SiteSettings;
use InvalidArgumentException;

/**
 * The amounts of an order, worked out in this one place:
 *
 *     subtotal = the sum of quantity x unit price over its lines
 *     total    = subtotal + shipping + tax
 *
 * Shipping is one flat amount per order, whatever is in it, from Site
 * settings (D-164). Tax is an amount the gateway may supply (plan section
 * 6, "Tax"); it is zero until the gateway has said what it charged, and
 * withTax() gives the totals once it has. The subtotal and the shipping
 * are what the site checks a payment against.
 */
final readonly class OrderTotals
{
    private function __construct(
        public Money $subtotal,
        public Money $shipping,
        public Money $tax,
        public Money $total,
    ) {}

    /**
     * @param  iterable<array{quantity: int, unit_price_cents: int}>  $lines
     *
     * @throws InvalidArgumentException For no lines, a quantity under one, or a negative price, shipping or tax.
     */
    public static function of(iterable $lines, Money $shipping, ?Money $tax = null): self
    {
        $tax ??= Money::zero();
        $subtotal = Money::zero();
        $count = 0;

        foreach ($lines as $line) {
            if ($line['quantity'] < 1) {
                throw new InvalidArgumentException('Every line of an order has a quantity of at least one.');
            }

            if ($line['unit_price_cents'] < 0) {
                throw new InvalidArgumentException('A line of an order cannot have a negative price.');
            }

            $subtotal = $subtotal->plus(Money::cents($line['unit_price_cents'])->times($line['quantity']));
            $count++;
        }

        if ($count === 0) {
            throw new InvalidArgumentException('An order has at least one line.');
        }

        if ($shipping->isNegative() || $tax->isNegative()) {
            throw new InvalidArgumentException('Shipping and tax cannot be negative.');
        }

        return new self($subtotal, $shipping, $tax, $subtotal->plus($shipping)->plus($tax));
    }

    /**
     * With the flat shipping rate of Site settings as it is now.
     *
     * @param  iterable<array{quantity: int, unit_price_cents: int}>  $lines
     */
    public static function withFlatShipping(iterable $lines, SiteSettings $settings): self
    {
        return self::of($lines, Money::cents((int) $settings->get(SettingKey::ShippingFlatCents)));
    }

    /** The same order, with the tax the gateway charged. */
    public function withTax(Money $tax): self
    {
        if ($tax->isNegative()) {
            throw new InvalidArgumentException('Shipping and tax cannot be negative.');
        }

        return new self($this->subtotal, $this->shipping, $tax, $this->subtotal->plus($this->shipping)->plus($tax));
    }

    /**
     * As the columns of an order.
     *
     * @return array{subtotal_cents: int, shipping_cents: int, tax_cents: int, total_cents: int, currency: string}
     */
    public function toColumns(): array
    {
        return [
            'subtotal_cents' => $this->subtotal->cents,
            'shipping_cents' => $this->shipping->cents,
            'tax_cents' => $this->tax->cents,
            'total_cents' => $this->total->cents,
            'currency' => Money::CURRENCY,
        ];
    }
}
