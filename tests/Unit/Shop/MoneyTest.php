<?php

namespace Tests\Unit\Shop;

use App\Shop\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_amounts_are_whole_cents_and_arithmetic_is_exact(): void
    {
        $price = Money::cents(1999);

        $this->assertSame(1999, $price->cents);
        $this->assertSame(5997, $price->times(3)->cents);
        $this->assertSame(2899, $price->plus(Money::cents(900))->cents);
        $this->assertSame(1499, $price->minus(Money::cents(500))->cents);
        $this->assertSame(0, $price->times(0)->cents);
        $this->assertTrue(Money::zero()->isZero());
        $this->assertTrue(Money::cents(10)->equals(Money::cents(4)->plus(Money::cents(6))));

        // Thirds of a dollar never lose a cent: there is no division.
        $this->assertSame(9999, Money::cents(3333)->times(3)->cents);
    }

    public function test_an_adjustment_may_be_negative(): void
    {
        $adjusted = Money::cents(8500)->plus(Money::cents(-1500));

        $this->assertSame(7000, $adjusted->cents);
        $this->assertTrue(Money::cents(-1)->isNegative());
        $this->assertFalse($adjusted->isNegative());
        $this->assertSame(-3000, Money::cents(-1500)->times(2)->cents);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function amounts(): array
    {
        return [
            'nothing' => [0, '$0', '$0.00'],
            'cents only' => [5, '$0.05', '$0.05'],
            'whole dollars' => [12000, '$120', '$120.00'],
            'dollars and cents' => [120050, '$1,200.50', '$1,200.50'],
            'ninety-nine cents' => [99, '$0.99', '$0.99'],
            'thousands' => [123456789, '$1,234,567.89', '$1,234,567.89'],
            'taken off' => [-1500, '-$15', '-$15.00'],
            'taken off, with cents' => [-1505, '-$15.05', '-$15.05'],
        ];
    }

    #[DataProvider('amounts')]
    public function test_it_is_written_as_dollars(int $cents, string $short, string $exact): void
    {
        $this->assertSame($short, Money::cents($cents)->format());
        $this->assertSame($exact, Money::cents($cents)->formatExact());
    }

    public function test_it_serializes_as_its_cents(): void
    {
        $this->assertSame('{"price":1250}', json_encode(['price' => Money::cents(1250)]));
    }

    public function test_an_amount_too_large_to_record_is_refused_not_wrapped(): void
    {
        $this->assertSame(Money::MAX_CENTS, Money::cents(Money::MAX_CENTS)->cents);

        foreach ([
            fn () => Money::cents(Money::MAX_CENTS + 1),
            fn () => Money::cents(Money::MAX_CENTS)->plus(Money::cents(1)),
            fn () => Money::cents(2_000_000_000)->times(3),
            fn () => Money::cents(PHP_INT_MAX - 1),
            fn () => Money::cents(5)->times(PHP_INT_MAX),
        ] as $tooMuch) {
            try {
                $tooMuch();
                $this->fail('An amount larger than the shop can record was accepted.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('larger than the shop can record', $e->getMessage());
            }
        }
    }

    public function test_a_negative_quantity_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::cents(100)->times(-1);
    }
}
