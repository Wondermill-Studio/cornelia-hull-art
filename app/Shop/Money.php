<?php

namespace App\Shop;

use InvalidArgumentException;
use JsonSerializable;

/**
 * An amount of US dollars in whole cents. The shop sells in dollars only;
 * there is no other currency here and no rate.
 *
 * All arithmetic is on integers, so nothing is ever rounded: there is no
 * division, and no fraction of a cent can arise. An amount may be negative
 * (a price adjustment that takes something off); whether a negative total
 * makes sense is for OrderTotals to refuse.
 */
final readonly class Money implements JsonSerializable
{
    public const CURRENCY = 'USD';

    /** The most a single amount may be: what an unsigned 32-bit column holds. */
    public const MAX_CENTS = 4_294_967_295;

    private function __construct(public int $cents) {}

    public static function cents(int $cents): self
    {
        if (abs($cents) > self::MAX_CENTS) {
            throw new InvalidArgumentException('The amount is larger than the shop can record.');
        }

        return new self($cents);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public function plus(self $other): self
    {
        return self::cents($this->cents + $other->cents);
    }

    public function minus(self $other): self
    {
        return self::cents($this->cents - $other->cents);
    }

    /** So many of them: a quantity, never a rate. */
    public function times(int $quantity): self
    {
        if ($quantity < 0) {
            throw new InvalidArgumentException('A quantity cannot be negative.');
        }

        // Checked before multiplying, so the product cannot overflow unseen.
        if ($quantity !== 0 && abs($this->cents) > intdiv(self::MAX_CENTS, $quantity)) {
            throw new InvalidArgumentException('The amount is larger than the shop can record.');
        }

        return new self($this->cents * $quantity);
    }

    public function equals(self $other): bool
    {
        return $this->cents === $other->cents;
    }

    public function isZero(): bool
    {
        return $this->cents === 0;
    }

    public function isNegative(): bool
    {
        return $this->cents < 0;
    }

    /**
     * As a price is written on the site: "$120", "$1,200.50". Whole dollars
     * when there are no cents, as App\Site\PublicPresenter writes them.
     */
    public function format(): string
    {
        $whole = number_format(intdiv(abs($this->cents), 100));
        $cents = abs($this->cents) % 100;

        return ($this->cents < 0 ? '-' : '').'$'.$whole.($cents === 0 ? '' : sprintf('.%02d', $cents));
    }

    /**
     * As an amount is written where amounts are added up (a cart, an order,
     * an email): always with cents, "$120.00".
     */
    public function formatExact(): string
    {
        return ($this->cents < 0 ? '-' : '').'$'.number_format(intdiv(abs($this->cents), 100)).sprintf('.%02d', abs($this->cents) % 100);
    }

    public function jsonSerialize(): int
    {
        return $this->cents;
    }
}
