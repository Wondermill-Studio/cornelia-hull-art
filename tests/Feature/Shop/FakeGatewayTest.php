<?php

namespace Tests\Feature\Shop;

use App\Enums\RefundState;
use App\Payments\CheckoutLine;
use App\Payments\CheckoutRequest;
use App\Payments\CheckoutStatus;
use App\Payments\CloseResult;
use App\Payments\CustomerFacts;
use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Exceptions\MessageRefused;
use App\Payments\Exceptions\OutcomeUnknown;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\GatewayEventKind;
use App\Payments\Gateways;
use App\Payments\PaymentGateway;
use App\Payments\TaxStrategy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

/**
 * The fake payment gateway (App\Payments\Fake): that it keeps the
 * interface's promises, does each awkward thing it can be told to, and
 * cannot be had in production. Every buyer here is made up.
 */
class FakeGatewayTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00'));
        $this->gateway = app(PaymentGateway::class);
    }

    // Which gateway ----------------------------------------------------------

    public function test_the_fake_gateway_is_the_one_in_use_where_no_stripe_key_is_set(): void
    {
        config(['shop.gateway' => null, 'shop.stripe.secret' => null]);

        $this->assertSame('fake', app(Gateways::class)->name());
        $this->assertInstanceOf(FakeGateway::class, app(PaymentGateway::class));
        $this->assertSame('fake', app(PaymentGateway::class)->name());

        config(['shop.stripe.secret' => '']);
        $this->assertSame('fake', app(Gateways::class)->name(), 'an empty key is no key');

        // With a key, Stripe is meant; half set up, it says what is missing
        // rather than quietly falling back to the fake one
        // (StripeSetUpTest has the rest).
        config(['shop.stripe.secret' => 'sk_test_PLACEHOLDER', 'shop.stripe.webhook_secret' => null]);
        $this->assertSame('stripe', app(Gateways::class)->name());
        $this->assertNotAvailable(fn () => app(PaymentGateway::class), 'STRIPE_WEBHOOK_SECRET');

        // Named outright, the fake one is used even with a key (local work).
        config(['shop.gateway' => ' Fake ']);
        $this->assertInstanceOf(FakeGateway::class, app(PaymentGateway::class));

        config(['shop.gateway' => 'paypal']);
        $this->assertNotAvailable(fn () => app(PaymentGateway::class), 'does not exist');
    }

    public function test_the_fake_gateway_cannot_be_had_in_production_by_any_route(): void
    {
        $this->app['env'] = 'production';

        // By default, because no key is set.
        config(['shop.gateway' => null, 'shop.stripe.secret' => null]);
        $this->assertNotAvailable(fn () => app(Gateways::class)->current(), 'cannot be used in production');
        $this->assertNotAvailable(fn () => app(PaymentGateway::class), 'cannot be used in production');

        // Named outright, also beside a key.
        config(['shop.gateway' => 'fake', 'shop.stripe.secret' => 'sk_test_PLACEHOLDER']);
        $this->assertNotAvailable(fn () => app(Gateways::class)->current(), 'cannot be used in production');
        $this->assertNotAvailable(fn () => app(Gateways::class)->named('fake'), 'cannot be used in production');

        // Made directly, past the chooser.
        $this->assertNotAvailable(fn () => new FakeGateway, 'cannot be used in production');
        $this->assertNotAvailable(fn () => app(FakeGateway::class), 'cannot be used in production');
        $this->assertNotAvailable(fn () => app()->make(FakeGateway::class), 'cannot be used in production');

        // The message names the setting and never a key.
        try {
            app(Gateways::class)->current();
        } catch (GatewayNotAvailable $e) {
            $this->assertStringNotContainsString('sk_test', $e->getMessage());
        }

        // Everywhere else that is not production it can be had: staging
        // that runs as "staging", the browser-testing instance.
        foreach (['local', 'testing', 'e2e', 'staging'] as $environment) {
            $this->app['env'] = $environment;
            $this->assertInstanceOf(FakeGateway::class, app(Gateways::class)->named('fake'), $environment);
        }
    }

    public function test_who_works_out_tax_is_a_setting(): void
    {
        $this->assertSame(TaxStrategy::None, app(Gateways::class)->taxStrategy());

        config(['shop.tax.strategy' => 'gateway']);
        $this->assertSame(TaxStrategy::Gateway, app(Gateways::class)->taxStrategy());

        config(['shop.tax.strategy' => 'whatever']);
        $this->assertNotAvailable(fn () => app(Gateways::class)->taxStrategy(), 'shop.tax.strategy');
    }

    // Opening a payment page -------------------------------------------------

    public function test_it_makes_a_payment_page_and_states_its_facts(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        $this->assertStringStartsWith('fake_cs_', $opened->reference);
        $this->assertStringEndsWith('/fake-gateway/pay/'.$opened->reference, $opened->url);

        $facts = $this->gateway->facts($opened->reference);
        $this->assertSame($opened->reference, $facts->reference);
        $this->assertSame(CheckoutStatus::Open, $facts->status);
        $this->assertFalse($facts->paid);
        // Like Stripe: the tax and the total are stated only once it was paid.
        $this->assertSame([21000, 900, null, null], [$facts->subtotalCents, $facts->shippingCents, $facts->taxCents, $facts->totalCents]);
        $this->assertFalse($facts->statesEveryAmount());
        $this->assertSame('USD', $facts->currency);
        $this->assertSame('4827-1936', $facts->orderReference);
        $this->assertSame([], $facts->refunds);
        $this->assertNull($facts->customer, 'nobody has paid yet');
        $this->assertSame([], Control::messages());
    }

    public function test_the_same_key_gives_the_same_page_and_never_a_second(): void
    {
        $first = $this->gateway->openCheckout($this->request());
        $again = $this->gateway->openCheckout($this->request());
        // Also from another process: a new gateway object, the same memory.
        $elsewhere = (new FakeGateway)->openCheckout($this->request());

        $this->assertSame($first->reference, $again->reference);
        $this->assertSame($first->url, $again->url);
        $this->assertSame($first->reference, $elsewhere->reference);
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());

        // Another key is another page, even for the same order.
        $other = $this->gateway->openCheckout($this->request(key: 'co_another_key'));
        $this->assertNotSame($first->reference, $other->reference);
        $this->assertSame(2, DB::table('fake_gateway_checkouts')->count());

        // Still the same page after it was paid.
        Control::pay($first->reference);
        $this->assertSame($first->reference, $this->gateway->openCheckout($this->request())->reference);
    }

    public function test_a_key_used_for_a_different_request_is_unknown_never_refused(): void
    {
        $this->gateway->openCheckout($this->request());

        // "Refused" would mean no page exists and what is held may be
        // released; but a page does exist for this key.
        foreach ([
            $this->request(shipping: 1000),
            $this->request(order: '1111-2222'),
            $this->request(lines: [new CheckoutLine('Heron', 12001, 1)]),
            $this->request(closesAt: now()->toImmutable()->addMinutes(45)),
        ] as $different) {
            try {
                $this->gateway->openCheckout($different);
                $this->fail('A key was accepted for a second, different request.');
            } catch (OutcomeUnknown $e) {
                $this->assertStringContainsString('different request', $e->getMessage());
            }
        }

        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
    }

    public function test_it_refuses_outright_what_a_real_gateway_would_and_makes_nothing(): void
    {
        foreach ([
            'no lines' => $this->request(lines: []),
            'nothing to pay' => $this->request(lines: [new CheckoutLine('Free', 0, 1)], shipping: 0),
            'another currency' => $this->request(currency: 'EUR'),
            'no country' => $this->request(country: 'USA'),
            'closing too soon' => $this->request(closesAt: now()->toImmutable()->addMinutes(29)),
            'closing in the past' => $this->request(closesAt: now()->toImmutable()->subMinute()),
        ] as $case => $request) {
            try {
                $this->gateway->openCheckout($request);
                $this->fail("A request with {$case} was accepted.");
            } catch (CheckoutRefused) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, DB::table('fake_gateway_checkouts')->count());

        // Exactly the minimum is enough.
        $this->gateway->openCheckout($this->request(closesAt: now()->toImmutable()->addMinutes(FakeGateway::MINIMUM_MINUTES)));
        $this->assertSame(35, config('shop.checkout.page_minutes'), 'the site asks for five minutes more than the minimum, for a clock that is slow and a request that takes a moment');
    }

    // Told to misbehave ------------------------------------------------------

    public function test_told_not_to_answer_it_makes_nothing_and_the_retry_makes_the_page(): void
    {
        Control::script('open', Control::NO_ANSWER);

        try {
            $this->gateway->openCheckout($this->request());
            $this->fail('It answered.');
        } catch (OutcomeUnknown) {
        }

        $this->assertSame(0, DB::table('fake_gateway_checkouts')->count());

        $opened = $this->gateway->openCheckout($this->request());
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
        $this->assertSame(CheckoutStatus::Open, $this->gateway->facts($opened->reference)->status);
    }

    public function test_told_to_lose_its_answer_it_has_made_the_page_and_the_same_key_recovers_it(): void
    {
        Control::script('open', Control::UNKNOWN_AFTER_MAKING);

        try {
            $this->gateway->openCheckout($this->request());
            $this->fail('It answered.');
        } catch (OutcomeUnknown) {
        }

        // The case of plan section 5: a page exists that the site has no reference for.
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
        $made = (string) DB::table('fake_gateway_checkouts')->value('reference');

        $recovered = $this->gateway->openCheckout($this->request());
        $this->assertSame($made, $recovered->reference);
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count(), 'never a second page');

        // Lost twice in a row: still one page, still recovered.
        Control::script('open', Control::UNKNOWN_AFTER_MAKING, times: 2);
        foreach ([1, 2] as $attempt) {
            try {
                $this->gateway->openCheckout($this->request());
                $this->fail("It answered on attempt {$attempt}.");
            } catch (OutcomeUnknown) {
            }
        }
        $this->assertSame($made, $this->gateway->openCheckout($this->request())->reference);
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
    }

    public function test_told_to_refuse_it_refuses_outright_once_and_makes_nothing(): void
    {
        Control::script('open', Control::REFUSE);

        try {
            $this->gateway->openCheckout($this->request());
            $this->fail('It did not refuse.');
        } catch (CheckoutRefused) {
        }

        $this->assertSame(0, DB::table('fake_gateway_checkouts')->count());
        $this->assertSame(0, DB::table('fake_gateway_scripts')->count(), 'used up');

        $opened = $this->gateway->openCheckout($this->request());

        // A refusal is never said of a key that has a page: it waits for a
        // request that makes nothing.
        Control::script('open', Control::REFUSE);
        $this->assertSame($opened->reference, $this->gateway->openCheckout($this->request())->reference);
        $this->expectException(CheckoutRefused::class);
        $this->gateway->openCheckout($this->request(key: 'co_another_key'));
    }

    public function test_told_to_be_unreachable_it_states_nothing_and_closes_nothing(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        Control::script('facts', Control::UNREACHABLE, times: 2);
        Control::script('close', Control::UNREACHABLE);

        foreach ([1, 2] as $attempt) {
            try {
                $this->gateway->facts($opened->reference);
                $this->fail("It stated facts on attempt {$attempt}.");
            } catch (GatewayUnreachable) {
            }
        }

        $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference));
        $this->assertSame('open', DB::table('fake_gateway_checkouts')->value('status'), 'nothing was closed');

        // Reachable again: the page is as it was, and closes.
        $this->assertSame(CheckoutStatus::Open, $this->gateway->facts($opened->reference)->status);
        $this->assertSame(CloseResult::Closed, $this->gateway->close($opened->reference));

        // Until told otherwise.
        Control::script('facts', Control::UNREACHABLE, times: null);
        foreach ([1, 2, 3] as $attempt) {
            try {
                $this->gateway->facts($opened->reference);
                $this->fail('It stated facts.');
            } catch (GatewayUnreachable) {
            }
        }
        Control::behave();
        $this->assertSame(CheckoutStatus::Expired, $this->gateway->facts($opened->reference)->status);
    }

    public function test_a_reference_it_does_not_know_is_said_to_be_unknown_which_is_not_the_same_as_not_answering(): void
    {
        $this->assertSame(CloseResult::NotFound, $this->gateway->close('fake_cs_nobody'));

        foreach ([fn () => $this->gateway->facts('fake_cs_nobody'), fn () => $this->gateway->factsByPayment('fake_pi_nobody')] as $ask) {
            try {
                $ask();
                $this->fail('It stated facts of something it does not know.');
            } catch (CheckoutNotFound) {
                // Reached, and it knows none: a statement about the reference.
            }
        }

        // And told to deny a page it does know.
        $opened = $this->gateway->openCheckout($this->request());
        Control::script('close', Control::NOT_FOUND);
        $this->assertSame(CloseResult::NotFound, $this->gateway->close($opened->reference));
        Control::script('facts', Control::NOT_FOUND);
        $this->expectException(CheckoutNotFound::class);
        $this->gateway->facts($opened->reference);
    }

    public function test_a_payment_has_a_reference_of_its_own_by_which_its_facts_are_found_and_its_refund_and_dispute_messages_name_it(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $this->assertNull($this->gateway->facts($opened->reference)->paymentReference);

        Control::pay($opened->reference);
        $payment = Control::paymentReferenceOf($opened->reference);
        $this->assertNotNull($payment);
        $this->assertStringStartsWith('fake_pi_', $payment);

        $facts = $this->gateway->factsByPayment($payment);
        $this->assertSame([$opened->reference, $payment, true, false], [$facts->reference, $facts->paymentReference, $facts->paid, $facts->disputed]);
        $this->assertTrue($facts->statesEveryAmount());

        foreach ([Control::refund($opened->reference, 500), Control::dispute($opened->reference)] as $number) {
            $signed = Control::signed($number);
            $event = $this->gateway->readMessage($signed['body'], $signed['signature']);
            $this->assertSame([null, $payment], [$event->reference, $event->paymentReference]);
        }

        $this->assertSame(GatewayEventKind::PaymentDisputed, $event->kind);
        $this->assertTrue($this->gateway->facts($opened->reference)->disputed);
    }

    public function test_it_can_only_be_told_what_it_knows_how_to_do(): void
    {
        foreach ([['open', 'unreachable'], ['facts', 'refuse'], ['pay', 'no_answer'], ['close', 'explode']] as [$operation, $behaviour]) {
            try {
                Control::script($operation, $behaviour);
                $this->fail("{$operation}/{$behaviour} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        Control::script('open', Control::REFUSE, times: 0);
    }

    // Paying, expiring, closing ------------------------------------------------

    public function test_a_payment_completes_the_page_and_sends_a_signed_message_with_the_buyer(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        $message = Control::pay($opened->reference);

        $facts = $this->gateway->facts($opened->reference);
        $this->assertSame(CheckoutStatus::Complete, $facts->status);
        $this->assertTrue($facts->paid);
        $this->assertSame(21900, $facts->totalCents);
        $this->assertSame('Ada Example', $facts->customer?->name);
        $this->assertSame('ada.example@example.com', $facts->customer?->email);
        $this->assertSame(['1 Example Street', 'Exampleville', 'IL', '00000', 'US'], [$facts->customer?->line1, $facts->customer?->city, $facts->customer?->state, $facts->customer?->postalCode, $facts->customer?->country]);

        $wire = Control::signed($message);
        $event = $this->gateway->readMessage($wire['body'], $wire['signature']);

        $this->assertSame($wire['event_id'], $event->id);
        $this->assertStringStartsWith('fake_evt_', $event->id);
        $this->assertSame(GatewayEventKind::CheckoutCompleted, $event->kind);
        $this->assertSame($opened->reference, $event->reference);
        $this->assertTrue($event->facts?->paid);
        $this->assertSame('4827-1936', $event->facts?->orderReference);
        $this->assertSame('Ada Example', $event->facts?->customer?->name);
        $this->assertTrue($event->occurredAt->equalTo(now()));

        // Paid once.
        try {
            Control::pay($opened->reference);
            $this->fail('A page was paid twice.');
        } catch (LogicException) {
        }

        // A buyer's details never show in a dump of the facts.
        $this->assertStringNotContainsString('Example Street', print_r($facts, true));
    }

    public function test_a_page_ships_only_to_the_country_it_was_asked_for(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        $this->expectException(LogicException::class);
        Control::pay($opened->reference, new CustomerFacts(email: 'bo.example@example.com', name: 'Bo Example', country: 'CA'));
    }

    public function test_a_message_delivered_twice_is_the_same_message_each_time(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $message = Control::pay($opened->reference);

        $first = Control::signed($message);
        $this->travel(90)->seconds();
        $second = Control::signed($message);

        // The same bytes and identifier; a new signature, as on a real retry.
        $this->assertSame($first['body'], $second['body']);
        $this->assertNotSame($first['signature'], $second['signature']);
        $one = $this->gateway->readMessage($first['body'], $first['signature']);
        $two = $this->gateway->readMessage($second['body'], $second['signature']);
        $this->assertSame($one->id, $two->id);
        $this->assertEquals($one->facts, $two->facts);
        $this->assertSame(2, Control::messages($opened->reference)[0]['deliveries']);
        $this->assertCount(1, Control::messages());
    }

    public function test_messages_can_be_delivered_in_any_order_and_each_states_what_was_true_when_it_was_made(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $paid = Control::pay($opened->reference);
        $this->travel(5)->minutes();
        $refunded = Control::refund($opened->reference, 5000);

        // The later one first.
        $late = Control::signed($refunded);
        $early = Control::signed($paid);
        $afterRefund = $this->gateway->readMessage($late['body'], $late['signature']);
        $atPayment = $this->gateway->readMessage($early['body'], $early['signature']);

        $this->assertSame(GatewayEventKind::RefundChanged, $afterRefund->kind);
        $this->assertSame(5000, $afterRefund->facts?->refundedCents());
        $this->assertSame(GatewayEventKind::CheckoutCompleted, $atPayment->kind);
        $this->assertSame([], $atPayment->facts?->refunds, 'stale: it knows of no refund');
        $this->assertTrue($atPayment->occurredAt->lessThan($afterRefund->occurredAt));

        // Asked now, the gateway states what is true now.
        $this->assertSame(5000, $this->gateway->facts($opened->reference)->refundedCents());
        $this->assertSame(['checkout_completed', 'refund_changed'], array_column(Control::messages($opened->reference), 'kind'));
    }

    public function test_a_page_whose_time_has_come_unpaid_expires_by_itself_and_says_so(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        $this->travel(30)->minutes();
        $this->assertSame(CheckoutStatus::Open, $this->gateway->facts($opened->reference)->status, 'not a minute early');

        $this->travel(1)->minutes();
        $facts = $this->gateway->facts($opened->reference);
        $this->assertSame(CheckoutStatus::Expired, $facts->status);
        $this->assertFalse($facts->paid);

        $messages = Control::messages($opened->reference);
        $this->assertSame(['checkout_expired'], array_column($messages, 'kind'));
        $this->gateway->facts($opened->reference);
        $this->assertCount(1, Control::messages($opened->reference), 'said once');

        $wire = Control::signed($messages[0]['id']);
        $event = $this->gateway->readMessage($wire['body'], $wire['signature']);
        $this->assertSame(GatewayEventKind::CheckoutExpired, $event->kind);
        $this->assertFalse($event->facts?->paid);

        // Closed is closed: it cannot be paid now, late or not.
        foreach ([false, true] as $late) {
            try {
                Control::pay($opened->reference, late: $late);
                $this->fail('An expired page was paid.');
            } catch (LogicException) {
            }
        }

        // The provider's own expiry can also be told outright.
        $other = $this->gateway->openCheckout($this->request(key: 'co_another_key', closesAt: now()->toImmutable()->addHour()));
        Control::expire($other->reference);
        $this->assertSame(CheckoutStatus::Expired, $this->gateway->facts($other->reference)->status);
    }

    public function test_a_payment_can_be_reported_after_the_page_should_have_closed(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $this->travel(40)->minutes();

        // Past its time, an ordinary payment is no longer possible…
        try {
            Control::pay($opened->reference);
            $this->fail('A page past its closing time was paid in the ordinary way.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('late: true', $e->getMessage());
        }

        // …but one made in its last moment is heard of only now.
        $message = Control::pay($opened->reference, late: true);

        $facts = $this->gateway->facts($opened->reference);
        $this->assertTrue($facts->paid, 'paid, however late: never "expired" because the time had passed');
        $this->assertSame(CheckoutStatus::Complete, $facts->status);
        $this->assertSame(CloseResult::AlreadyPaid, $this->gateway->close($opened->reference));
        $this->assertSame(['checkout_completed'], array_column(Control::messages($opened->reference), 'kind'));

        $wire = Control::signed($message);
        $this->assertTrue($this->gateway->readMessage($wire['body'], $wire['signature'])->facts?->paid);
    }

    public function test_closing_a_page_closes_it_or_says_it_was_already_paid(): void
    {
        $open = $this->gateway->openCheckout($this->request());

        $this->assertSame(CloseResult::Closed, $this->gateway->close($open->reference));
        $this->assertSame(CheckoutStatus::Expired, $this->gateway->facts($open->reference)->status);
        $this->assertSame(['checkout_expired'], array_column(Control::messages($open->reference), 'kind'));
        // Asked again: still closed, and nothing more is said.
        $this->assertSame(CloseResult::Closed, $this->gateway->close($open->reference));
        $this->assertCount(1, Control::messages($open->reference));

        $paid = $this->gateway->openCheckout($this->request(key: 'co_another_key'));
        Control::pay($paid->reference);
        $this->assertSame(CloseResult::AlreadyPaid, $this->gateway->close($paid->reference));
        $this->assertTrue($this->gateway->facts($paid->reference)->paid, 'closing never undoes a payment');
    }

    // Wrong facts ------------------------------------------------------------

    public function test_it_can_state_a_wrong_amount_currency_or_order_in_its_facts_and_its_messages(): void
    {
        $cases = [
            'a wrong amount' => [['subtotal_cents' => 1000, 'total_cents' => 1900], fn ($facts) => $this->assertSame([1000, 1900], [$facts->subtotalCents, $facts->totalCents])],
            'a wrong currency' => [['currency' => 'EUR'], fn ($facts) => $this->assertSame('EUR', $facts->currency)],
            'another order' => [['order_reference' => '1111-2222'], fn ($facts) => $this->assertSame('1111-2222', $facts->orderReference)],
            'wrong shipping' => [['shipping_cents' => 0], fn ($facts) => $this->assertSame(0, $facts->shippingCents)],
            'complete but not paid' => [['paid' => false], fn ($facts) => $this->assertSame([CheckoutStatus::Complete, false], [$facts->status, $facts->paid])],
        ];

        foreach (array_values($cases) as $number => [$wrong, $check]) {
            $opened = $this->gateway->openCheckout($this->request(key: 'co_key_'.$number));
            Control::misstate($opened->reference, $wrong);
            $message = Control::pay($opened->reference);

            $check($this->gateway->facts($opened->reference));
            $wire = Control::signed($message);
            $check($this->gateway->readMessage($wire['body'], $wire['signature'])->facts);
        }

        // A message that contradicts what is true: "expired" for a paid page.
        $opened = $this->gateway->openCheckout($this->request(key: 'co_key_contradiction'));
        Control::pay($opened->reference);
        Control::misstate($opened->reference, ['status' => 'expired', 'paid' => false]);
        $wire = Control::signed(Control::queueMessage(GatewayEventKind::CheckoutExpired, $opened->reference));
        $event = $this->gateway->readMessage($wire['body'], $wire['signature']);
        $this->assertSame([GatewayEventKind::CheckoutExpired, false], [$event->kind, $event->facts?->paid]);

        $this->expectException(InvalidArgumentException::class);
        Control::misstate($opened->reference, ['reference' => 'fake_cs_other']);
    }

    // Refunds ----------------------------------------------------------------

    public function test_partial_and_full_refunds_are_stated_with_their_amounts(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        try {
            Control::refund($opened->reference, 100);
            $this->fail('An unpaid checkout was refunded.');
        } catch (LogicException) {
        }

        Control::pay($opened->reference);
        $partial = Control::refund($opened->reference, 5000);

        $facts = $this->gateway->facts($opened->reference);
        $this->assertCount(1, $facts->refunds);
        $this->assertSame(5000, $facts->refunds[0]->amountCents);
        $this->assertSame(RefundState::Succeeded, $facts->refunds[0]->state);
        $this->assertStringStartsWith('fake_re_', $facts->refunds[0]->reference);
        $this->assertSame(5000, $facts->refundedCents());
        $this->assertTrue($facts->paid, 'a refund does not make it unpaid');
        $this->assertSame(21900, $facts->totalCents, 'nor change what was charged');

        // One that did not go through is stated and does not count.
        Control::refund($opened->reference, 700, RefundState::Failed);
        $this->assertSame(5000, $this->gateway->facts($opened->reference)->refundedCents());
        $this->assertCount(2, $this->gateway->facts($opened->reference)->refunds);

        try {
            Control::refund($opened->reference, 16901);
            $this->fail('More was refunded than was paid.');
        } catch (LogicException) {
        }

        // The rest: a full refund.
        $full = Control::refund($opened->reference);
        $facts = $this->gateway->facts($opened->reference);
        $this->assertSame(21900, $facts->refundedCents());
        $this->assertSame([5000, 700, 16900], array_map(fn ($refund) => $refund->amountCents, $facts->refunds));

        $wire = Control::signed($partial);
        $then = $this->gateway->readMessage($wire['body'], $wire['signature']);
        $this->assertSame(GatewayEventKind::RefundChanged, $then->kind);
        $this->assertSame(5000, $then->facts?->refundedCents(), 'as it stood then');
        $wire = Control::signed($full);
        $this->assertSame(21900, $this->gateway->readMessage($wire['body'], $wire['signature'])->facts?->refundedCents());

        try {
            Control::refund($opened->reference, 1);
            $this->fail('A fully refunded payment was refunded again.');
        } catch (LogicException) {
        }
    }

    // Tax --------------------------------------------------------------------

    public function test_asked_to_work_out_tax_it_states_what_it_charged_and_leaves_the_amount_before_tax_alone(): void
    {
        $opened = $this->gateway->openCheckout($this->request(tax: TaxStrategy::Gateway));
        Control::pay($opened->reference, taxCents: 1533);

        $facts = $this->gateway->facts($opened->reference);
        $this->assertSame([21000, 900, 1533, 23433], [$facts->subtotalCents, $facts->shippingCents, $facts->taxCents, $facts->totalCents]);

        // Not asked to, it charges none, and cannot be made to.
        $plain = $this->gateway->openCheckout($this->request(key: 'co_another_key'));
        $this->expectException(LogicException::class);
        Control::pay($plain->reference, taxCents: 1);
    }

    // Signatures -------------------------------------------------------------

    public function test_a_message_is_believed_only_with_a_signature_that_holds_for_its_exact_bytes(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $wire = Control::signed(Control::pay($opened->reference));

        $this->assertSame(GatewayEventKind::CheckoutCompleted, $this->gateway->readMessage($wire['body'], $wire['signature'])->kind);

        $forged = (string) json_encode(['id' => 'fake_evt_forged', 'kind' => 'checkout_completed', 'created' => now()->getTimestamp(), 'facts' => ['paid' => true]]);
        $at = now()->getTimestamp();

        $refused = [
            'no signature' => [$wire['body'], null],
            'an empty signature' => [$wire['body'], ''],
            'a signature of the wrong shape' => [$wire['body'], 'v1='.str_repeat('a', 64)],
            'a made-up signature' => [$wire['body'], 't='.$at.',v1='.str_repeat('a', 64)],
            'one changed byte' => [str_replace('21900', '21901', $wire['body']), $wire['signature']],
            'a space added' => [$wire['body'].' ', $wire['signature']],
            'another message under this signature' => [$forged, $wire['signature']],
            'a signature made with another secret' => [$forged, 't='.$at.',v1='.hash_hmac('sha256', $at.'.'.$forged, 'guessed-secret')],
            'the time changed after signing' => [$wire['body'], preg_replace('/t=\d+/', 't='.($at + 1), $wire['signature'])],
        ];

        foreach ($refused as $case => [$body, $signature]) {
            try {
                $this->gateway->readMessage($body, $signature);
                $this->fail("A message with {$case} was believed.");
            } catch (MessageRefused $e) {
                $this->assertStringContainsString('signature', $e->getMessage(), $case);
            }
        }
    }

    public function test_an_old_signature_is_refused_and_a_fresh_one_for_the_same_message_is_not(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $message = Control::pay($opened->reference);
        $wire = Control::signed($message);

        $this->travel(config('shop.fake.tolerance_seconds'))->seconds();
        $this->assertNotNull($this->gateway->readMessage($wire['body'], $wire['signature']), 'at the edge of the tolerance');

        $this->travel(1)->seconds();
        try {
            $this->gateway->readMessage($wire['body'], $wire['signature']);
            $this->fail('A signature older than the tolerance was believed.');
        } catch (MessageRefused) {
        }

        // Nor one dated in the future beyond it.
        $future = FakeGateway::sign($wire['body'], now()->getTimestamp() + 301);
        try {
            $this->gateway->readMessage($wire['body'], $future);
            $this->fail('A signature from the future was believed.');
        } catch (MessageRefused) {
        }

        // Delivered again, as a provider retries, it is signed afresh.
        $again = Control::signed($message);
        $this->assertSame($wire['event_id'], $this->gateway->readMessage($again['body'], $again['signature'])->id);
    }

    public function test_a_signed_message_that_cannot_be_read_is_refused_and_one_of_no_use_is_other(): void
    {
        foreach ([
            'not JSON' => 'not json at all',
            'a list' => '[1,2,3]',
            'no identifier' => '{"kind":"checkout_completed","created":1}',
            'no time' => '{"id":"fake_evt_x","kind":"checkout_completed"}',
            'a kind that needs facts, without them' => '{"id":"fake_evt_x","kind":"checkout_completed","created":1}',
            'facts half there' => '{"id":"fake_evt_x","kind":"checkout_expired","created":1,"facts":{"reference":"fake_cs_x","paid":false}}',
            'an amount that is text' => '{"id":"fake_evt_x","kind":"checkout_completed","created":1,"facts":{"reference":"r","status":"complete","paid":true,"subtotal_cents":"100","shipping_cents":0,"tax_cents":0,"total_cents":100,"currency":"USD","order_reference":"1"}}',
            'paid said in words' => '{"id":"fake_evt_x","kind":"checkout_completed","created":1,"facts":{"reference":"r","status":"complete","paid":"yes","subtotal_cents":100,"shipping_cents":0,"tax_cents":0,"total_cents":100,"currency":"USD","order_reference":"1"}}',
        ] as $case => $body) {
            try {
                $this->gateway->readMessage($body, FakeGateway::sign($body));
                $this->fail("A message that was {$case} was read.");
            } catch (MessageRefused $e) {
                $this->assertStringContainsString('could not be read', $e->getMessage(), $case);
            }
        }

        // A kind the shop has no use for is read, as "other", with no facts.
        $body = '{"id":"fake_evt_y","kind":"customer.updated","created":'.now()->getTimestamp().',"reference":"fake_cs_z"}';
        $event = $this->gateway->readMessage($body, FakeGateway::sign($body));
        $this->assertSame([GatewayEventKind::Other, 'fake_cs_z', null], [$event->kind, $event->reference, $event->facts]);
    }

    public function test_the_signing_secret_is_local_and_can_be_given(): void
    {
        $body = '{"id":"fake_evt_y","kind":"other","created":'.now()->getTimestamp().'}';
        $signature = FakeGateway::sign($body);

        config(['shop.fake.secret' => 'another-local-secret']);
        try {
            $this->gateway->readMessage($body, $signature);
            $this->fail('A signature made with the earlier secret was believed.');
        } catch (MessageRefused) {
        }

        $this->assertSame('fake_evt_y', $this->gateway->readMessage($body, FakeGateway::sign($body))->id);
        $this->assertStringNotContainsString('another-local-secret', FakeGateway::sign($body));
    }

    // The rule about transactions --------------------------------------------

    public function test_it_can_hold_the_shop_to_never_calling_a_gateway_inside_a_transaction(): void
    {
        // These tests themselves run inside one transaction.
        config(['shop.fake.max_transaction_level' => DB::transactionLevel()]);
        $opened = $this->gateway->openCheckout($this->request());

        foreach ([
            fn () => $this->gateway->openCheckout($this->request(key: 'co_another_key')),
            fn () => $this->gateway->facts($opened->reference),
            fn () => $this->gateway->close($opened->reference),
        ] as $call) {
            try {
                DB::transaction($call);
                $this->fail('The gateway was called with a transaction open.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('transaction open', $e->getMessage());
            }
        }

        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
        $this->assertSame(CheckoutStatus::Open, $this->gateway->facts($opened->reference)->status);
    }

    /** L12: most of the shop catches whatever a gateway call throws, so the refusal alone could pass unseen. */
    public function test_a_call_inside_a_transaction_is_remembered_even_when_its_caller_swallowed_the_refusal(): void
    {
        config(['shop.fake.max_transaction_level' => DB::transactionLevel()]);
        $opened = $this->gateway->openCheckout($this->request());
        FakeGateway::forgetTransactionViolations();

        DB::transaction(function () use ($opened): void {
            try {
                $this->gateway->facts($opened->reference);
            } catch (\Throwable) {
                // As ReceiveMessage, Reconcile and Quotes::sweep() do.
            }
        });

        $violations = FakeGateway::transactionViolations();
        FakeGateway::forgetTransactionViolations();
        $this->assertCount(1, $violations);
        $this->assertStringStartsWith('facts at transaction level ', $violations[0]);
    }

    public function test_everything_it_remembers_can_be_forgotten(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        Control::pay($opened->reference);
        Control::refund($opened->reference, 100);
        Control::script('close', Control::UNREACHABLE, times: null);

        Control::reset();

        foreach (['fake_gateway_checkouts', 'fake_gateway_refunds', 'fake_gateway_messages', 'fake_gateway_scripts'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    // ------------------------------------------------------------------------

    /**
     * @param  list<CheckoutLine>|null  $lines
     */
    private function request(
        string $key = 'co_the_first_key',
        ?array $lines = null,
        int $shipping = 900,
        string $order = '4827-1936',
        string $currency = 'USD',
        string $country = 'US',
        ?CarbonImmutable $closesAt = null,
        TaxStrategy $tax = TaxStrategy::None,
    ): CheckoutRequest {
        return new CheckoutRequest(
            idempotencyKey: $key,
            orderReference: $order,
            lines: $lines ?? [new CheckoutLine('Heron at first light', 12000, 1, 'Acrylic on river stone'), new CheckoutLine('Print: Heron', 4500, 2, 'A4')],
            shippingCents: $shipping,
            currency: $currency,
            allowedCountry: $country,
            // Fixed for the whole test, as a checkout's own row fixes it.
            closesAt: $closesAt ?? CarbonImmutable::parse('2026-12-07 10:31:00'),
            successUrl: 'http://corneliahull.localhost/order/made-up-token',
            cancelUrl: 'http://corneliahull.localhost/cart',
            tax: $tax,
        );
    }

    private function assertNotAvailable(callable $ask, string $because): void
    {
        try {
            $ask();
            $this->fail('A gateway was had that should not be available.');
        } catch (GatewayNotAvailable $e) {
            $this->assertStringContainsString($because, $e->getMessage());
        } catch (BindingResolutionException $e) {
            $this->assertInstanceOf(GatewayNotAvailable::class, $e->getPrevious());
            $this->assertStringContainsString($because, (string) $e->getPrevious()?->getMessage());
        }
    }
}
