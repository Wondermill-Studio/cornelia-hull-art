<?php

namespace Tests\Feature\Shop;

use App\Payments\CheckoutLine;
use App\Payments\CheckoutRequest;
use App\Payments\CheckoutStatus;
use App\Payments\CloseResult;
use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Exceptions\MessageRefused;
use App\Payments\Exceptions\OutcomeUnknown;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\GatewayEventKind;
use App\Payments\PaymentGateway;
use App\Payments\RefusalCode;
use App\Payments\TaxStrategy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Shop\FakeStripe;
use Tests\TestCase;

/**
 * What the shop relies on from any payment gateway
 * (App\Payments\PaymentGateway), asked of each implementation in the same
 * words: the fake one, and Stripe's against a stand-in for its API. The
 * shop's own tests (plan section 7) run against the fake gateway; this is
 * what makes them say something about the other.
 *
 * For Stripe this shows that the site's code keeps the interface's
 * promises when Stripe answers as documented. Whether Stripe does answer
 * so is UNVERIFIED until the checks of docs/stripe.md are done.
 */
class PaymentGatewayContractTest extends TestCase
{
    use RefreshDatabase;

    private ?FakeStripe $stripe = null;

    private PaymentGateway $gateway;

    /**
     * @return array<string, array{0: string}>
     */
    public static function gateways(): array
    {
        return ['the fake gateway' => ['fake'], 'Stripe' => ['stripe']];
    }

    private function use(string $which): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00'));

        if ($which === 'stripe') {
            config(['shop.gateway' => 'stripe', 'shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.webhook_secret' => FakeStripe::WEBHOOK_SECRET]);
            $this->stripe = FakeStripe::install();
        } else {
            config(['shop.gateway' => 'fake', 'shop.fake.max_transaction_level' => DB::transactionLevel()]);
        }

        $this->gateway = app(PaymentGateway::class);
        $this->assertSame($which, $this->gateway->name());
    }

    protected function tearDown(): void
    {
        $faults = $this->stripe !== null ? $this->stripe->faults : [];
        parent::tearDown();

        $this->assertSame([], $faults, 'the stand-in for Stripe failed by itself');
    }

    // What each gateway's world can be made to do -----------------------------

    /** The buyer pays. @return array{body: string, signature: string|null} The message the gateway then sends. */
    private function pay(string $reference): array
    {
        if ($this->stripe !== null) {
            $this->stripe->pay($reference);

            return $this->stripe->sessionEvent('checkout.session.completed', $reference);
        }

        return Control::signed(Control::pay($reference));
    }

    private function failNext(string $operation): void
    {
        $this->stripe !== null
            ? $this->stripe->script(['open' => 'create', 'facts' => 'retrieve', 'close' => 'expire'][$operation], 'no_answer')
            : Control::script($operation, ['open' => Control::NO_ANSWER, 'facts' => Control::UNREACHABLE, 'close' => Control::UNREACHABLE][$operation]);
    }

    private function unknownReference(): string
    {
        return $this->stripe !== null ? 'cs_test_FAKEnosuchpage' : 'fake_cs_nosuchpage';
    }

    private function request(string $key = 'co_contract_key', ?array $lines = null, int $shipping = 900): CheckoutRequest
    {
        return new CheckoutRequest(
            idempotencyKey: $key,
            orderReference: '4827-1936',
            lines: $lines ?? [new CheckoutLine('Heron at first light', 12000, 1, 'Acrylic on river stone'), new CheckoutLine('Print: Heron', 4500, 2, 'A4')],
            shippingCents: $shipping,
            currency: 'USD',
            allowedCountry: 'US',
            closesAt: CarbonImmutable::parse('2026-12-07 10:31:00'),
            successUrl: 'https://shop.example.test/order/made-up-token',
            cancelUrl: 'https://shop.example.test/cart',
            tax: TaxStrategy::None,
        );
    }

    // The promises -------------------------------------------------------------

    #[DataProvider('gateways')]
    public function test_a_page_is_made_once_for_a_key_however_often_it_is_asked_for(string $which): void
    {
        $this->use($which);

        $first = $this->gateway->openCheckout($this->request());
        $again = $this->gateway->openCheckout($this->request());
        $other = $this->gateway->openCheckout($this->request(key: 'co_another_key'));

        $this->assertNotSame('', $first->reference);
        $this->assertNotSame('', $first->url);
        $this->assertSame([$first->reference, $first->url], [$again->reference, $again->url]);
        $this->assertNotSame($first->reference, $other->reference);
    }

    #[DataProvider('gateways')]
    public function test_an_open_page_states_whose_it_is_and_that_nothing_was_paid(string $which): void
    {
        $this->use($which);
        $opened = $this->gateway->openCheckout($this->request());
        $facts = $this->gateway->facts($opened->reference);

        $this->assertSame([$opened->reference, CheckoutStatus::Open, false, '4827-1936', 'USD', 21000], [
            $facts->reference, $facts->status, $facts->paid, $facts->orderReference, strtoupper($facts->currency), $facts->subtotalCents,
        ]);
        $this->assertSame([], $facts->refunds);
        $this->assertFalse($facts->disputed);
        $this->assertNull($facts->customer);
    }

    #[DataProvider('gateways')]
    public function test_a_paid_page_states_every_amount_and_they_add_up(string $which): void
    {
        $this->use($which);
        $opened = $this->gateway->openCheckout($this->request());
        $message = $this->pay($opened->reference);
        $facts = $this->gateway->facts($opened->reference);

        $this->assertSame([CheckoutStatus::Complete, true], [$facts->status, $facts->paid]);
        $this->assertTrue($facts->statesEveryAmount());
        $this->assertSame([21000, 900, 0, 21900], [$facts->subtotalCents, $facts->shippingCents, $facts->taxCents, $facts->totalCents]);
        $this->assertNotNull($facts->paymentReference);
        $this->assertNotNull($facts->customer);
        $this->assertNotNull($facts->customer->email);
        $this->assertSame('US', $facts->customer->country);

        // By its payment, the same page.
        $this->assertSame($opened->reference, $this->gateway->factsByPayment($facts->paymentReference)->reference);

        // And its message, signed, says which page to ask about.
        $event = $this->gateway->readMessage($message['body'], $message['signature']);
        $this->assertSame([GatewayEventKind::CheckoutCompleted, $opened->reference], [$event->kind, $event->reference]);
        $this->assertNotSame('', $event->id);
    }

    #[DataProvider('gateways')]
    public function test_closing_answers_closed_already_paid_or_not_found_and_means_it(string $which): void
    {
        $this->use($which);

        $open = $this->gateway->openCheckout($this->request());
        $this->assertSame(CloseResult::Closed, $this->gateway->close($open->reference));
        $this->assertSame([CheckoutStatus::Expired, false], [$this->gateway->facts($open->reference)->status, $this->gateway->facts($open->reference)->paid]);
        $this->assertSame(CloseResult::Closed, $this->gateway->close($open->reference), 'closing twice is closing');

        $paid = $this->gateway->openCheckout($this->request(key: 'co_another_key'));
        $this->pay($paid->reference);
        $this->assertSame(CloseResult::AlreadyPaid, $this->gateway->close($paid->reference));
        $this->assertTrue($this->gateway->facts($paid->reference)->paid, 'closing never undoes a payment');

        $this->assertSame(CloseResult::NotFound, $this->gateway->close($this->unknownReference()));
    }

    #[DataProvider('gateways')]
    public function test_a_page_or_payment_the_gateway_does_not_know_is_not_found(string $which): void
    {
        $this->use($which);

        foreach ([fn () => $this->gateway->facts($this->unknownReference()), fn () => $this->gateway->factsByPayment('pi_test_FAKEnosuchpayment')] as $ask) {
            try {
                $ask();
                $this->fail('There is no such thing.');
            } catch (CheckoutNotFound) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[DataProvider('gateways')]
    public function test_no_answer_is_unknown_unreachable_or_unknown_and_never_a_refusal_or_a_closing(string $which): void
    {
        $this->use($which);

        $this->failNext('open');
        try {
            $this->gateway->openCheckout($this->request());
            $this->fail('It did not answer.');
        } catch (OutcomeUnknown) {
            $this->addToAssertionCount(1);
        }

        $opened = $this->gateway->openCheckout($this->request());

        $this->failNext('facts');
        try {
            $this->gateway->facts($opened->reference);
            $this->fail('It did not answer.');
        } catch (GatewayUnreachable) {
            $this->addToAssertionCount(1);
        }

        $this->failNext('close');
        $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference));
        $this->assertSame(CheckoutStatus::Open, $this->gateway->facts($opened->reference)->status);
    }

    #[DataProvider('gateways')]
    public function test_nothing_to_pay_is_refused(string $which): void
    {
        $this->use($which);

        try {
            $this->gateway->openCheckout($this->request(lines: [], shipping: 0));
            $this->fail('There is nothing to pay for.');
        } catch (CheckoutRefused $refused) {
            $this->assertSame(RefusalCode::NothingToPay, $refused->why);
        }
    }

    #[DataProvider('gateways')]
    public function test_a_message_is_believed_only_with_its_own_signature_over_its_exact_bytes(string $which): void
    {
        $this->use($which);
        $opened = $this->gateway->openCheckout($this->request());
        $message = $this->pay($opened->reference);

        $this->assertNotSame('', $this->gateway->signatureHeader());

        foreach ([[$message['body'], null], [$message['body'], ''], [$message['body'].' ', $message['signature']], [$message['body'], 't=1,v1=00'], ['', $message['signature']]] as [$body, $signature]) {
            try {
                $this->gateway->readMessage($body, $signature);
                $this->fail('It should have been refused.');
            } catch (MessageRefused) {
                $this->addToAssertionCount(1);
            }
        }

        $this->travel(6)->minutes();
        $this->expectException(MessageRefused::class);
        $this->gateway->readMessage($message['body'], $message['signature']);
    }
}
