<?php

namespace Tests\Unit\Shop;

use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Enums\OrderItemKind;
use App\Enums\OrderOrigin;
use App\Enums\PaymentState;
use App\Enums\QuoteState;
use App\Enums\RefundState;
use App\Enums\RequestKind;
use App\Enums\RequestState;
use App\Enums\ReservationState;
use App\Enums\SalesMethod;
use App\Enums\SendingState;
use App\Enums\SeriesOrderMode;
use App\Enums\ShipmentSender;
use App\Enums\ShipmentStatus;
use PHPUnit\Framework\TestCase;

/**
 * The whole table of each state of the shop: every change that is allowed
 * is listed here, and every other is not.
 */
class StatesTest extends TestCase
{
    public function test_payment_changes_only_as_the_plan_allows(): void
    {
        $this->assertSame(['waiting', 'paid', 'partly_refunded', 'refunded', 'not_completed'], array_column(PaymentState::cases(), 'value'));

        $this->assertTable(PaymentState::cases(), [
            'waiting' => ['paid', 'not_completed'],
            'paid' => ['partly_refunded', 'refunded'],
            'partly_refunded' => ['refunded'],
            // Final. A refund never leads back to paid, and a payment for
            // an order that was not completed does not add up.
            'refunded' => [],
            'not_completed' => [],
        ]);

        $this->assertSame([PaymentState::Paid, PaymentState::PartlyRefunded], PaymentState::thatCanBecome(PaymentState::Refunded));
        $this->assertSame([], PaymentState::thatCanBecome(PaymentState::Waiting));
        $this->assertTrue(PaymentState::Refunded->wasPaid());
        $this->assertFalse(PaymentState::NotCompleted->wasPaid());
        $this->assertFalse(PaymentState::Waiting->wasPaid());
    }

    public function test_a_checkout_changes_only_as_the_plan_allows(): void
    {
        $this->assertSame(['starting', 'open', 'paid', 'closed', 'failed', 'ended'], array_column(CheckoutState::cases(), 'value'));

        $this->assertTable(CheckoutState::cases(), [
            // Ended: by a person, of a checkout whose page was never offered.
            'starting' => ['open', 'failed', 'ended'],
            'open' => ['paid', 'closed'],
            // Final: paid is never undone by a later "expired".
            'paid' => [],
            'closed' => [],
            'failed' => [],
            // Final: an ended checkout never becomes open.
            'ended' => [],
        ]);

        $this->assertSame([CheckoutState::Starting, CheckoutState::Open, CheckoutState::Paid], array_values(array_filter(CheckoutState::cases(), fn (CheckoutState $state) => $state->isLive())));
    }

    public function test_a_reservation_changes_only_as_the_plan_allows(): void
    {
        $this->assertSame(['held', 'taken', 'released'], array_column(ReservationState::cases(), 'value'));

        $this->assertTable(ReservationState::cases(), [
            'held' => ['taken', 'released'],
            'taken' => ['released'],
            'released' => [],
        ]);

        $this->assertTrue(ReservationState::Held->isLive());
        $this->assertTrue(ReservationState::Taken->isLive());
        $this->assertFalse(ReservationState::Released->isLive());
    }

    public function test_a_quote_changes_only_as_the_plan_allows(): void
    {
        $this->assertSame(['sent', 'being_withdrawn', 'withdrawn', 'replaced', 'expired', 'paid'], array_column(QuoteState::cases(), 'value'));

        $this->assertTable(QuoteState::cases(), [
            'sent' => ['being_withdrawn', 'withdrawn', 'replaced', 'expired', 'paid'],
            // The payment page could not yet be closed: it ends as what
            // was meant, or as paid if the buyer was quicker.
            'being_withdrawn' => ['withdrawn', 'replaced', 'expired', 'paid'],
            'withdrawn' => [],
            'replaced' => [],
            'expired' => [],
            'paid' => [],
        ]);
    }

    public function test_every_case_has_words_for_it(): void
    {
        $enums = [
            PaymentState::class, CheckoutState::class, ReservationState::class, QuoteState::class,
            SalesMethod::class, OrderOrigin::class, OrderItemKind::class, SendingState::class,
            AttentionReason::class, RefundState::class, ShipmentSender::class, ShipmentStatus::class,
            SeriesOrderMode::class, RequestKind::class, RequestState::class,
        ];

        foreach ($enums as $enum) {
            $labels = array_map(fn ($case) => $case->label(), $enum::cases());

            $this->assertSame($labels, array_unique($labels), "{$enum}: two cases share a label");

            foreach ($labels as $label) {
                $this->assertNotSame('', trim($label));
                // Words for people: no identifiers, none of the provider's vocabulary.
                $this->assertDoesNotMatchRegularExpression('/_|stripe|webhook|session|idempot/i', $label, $enum);
            }
        }

        $this->assertSame('Waiting for payment', PaymentState::Waiting->label());
        $this->assertSame('Not completed', PaymentState::NotCompleted->label());
        $this->assertSame('Partly refunded', PaymentState::PartlyRefunded->label());
        $this->assertSame(['nothing to do yet', 'to send', 'sent'], array_map(fn (SendingState $state) => strtolower($state->label()), SendingState::cases()));
        $this->assertSame(['fixed_price', 'display_only'], array_column(SalesMethod::cases(), 'value'));
        $this->assertSame(['cart', 'quote'], array_column(OrderOrigin::cases(), 'value'));
        $this->assertSame(['original', 'print', 'made_to_order'], array_column(OrderItemKind::cases(), 'value'));
        $this->assertSame(['direct', 'approved_first'], array_column(SeriesOrderMode::cases(), 'value'));
    }

    /**
     * @param  list<PaymentState|CheckoutState|ReservationState|QuoteState>  $cases
     * @param  array<string, list<string>>  $allowed
     */
    private function assertTable(array $cases, array $allowed): void
    {
        $this->assertSame(array_column($cases, 'value'), array_keys($allowed), 'The table must name every state.');

        foreach ($cases as $from) {
            foreach ($cases as $to) {
                $this->assertSame(
                    in_array($to->value, $allowed[$from->value], true),
                    $from->canBecome($to),
                    "{$from->value} -> {$to->value}",
                );
            }

            $this->assertFalse($from->canBecome($from), "{$from->value} -> itself is not a change");
        }
    }
}
