<?php

namespace Tests\Feature\Shop;

use App\Enums\RefundState;
use App\Payments\CheckoutLine;
use App\Payments\CheckoutRequest;
use App\Payments\CheckoutStatus;
use App\Payments\CloseResult;
use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Exceptions\OutcomeUnknown;
use App\Payments\Gateways;
use App\Payments\PaymentGateway;
use App\Payments\RefusalCode;
use App\Payments\Stripe\SessionRequest;
use App\Payments\Stripe\StripeClient;
use App\Payments\Stripe\StripeGateway;
use App\Payments\TaxStrategy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Shop\FakeStripe;
use Tests\TestCase;
use Throwable;

/**
 * The Stripe gateway (App\Payments\Stripe) against a stand-in for Stripe's
 * API built by hand from its documentation (Tests\Support\Shop\FakeStripe).
 * No test here calls Stripe, and none proves what Stripe does: each fixes
 * what the site does with an answer of a documented shape. The real thing
 * is UNVERIFIED until the test-mode checks of docs/stripe.md are done.
 */
class StripeGatewayTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripe $stripe;

    private PaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00'));
        config([
            'shop.gateway' => null,
            'shop.stripe.secret' => FakeStripe::KEY,
            'shop.stripe.webhook_secret' => FakeStripe::WEBHOOK_SECRET,
            'shop.stripe.mode' => null,
        ]);
        $this->stripe = FakeStripe::install();
        $this->gateway = app(PaymentGateway::class);
    }

    protected function tearDown(): void
    {
        $faults = $this->stripe->faults;
        parent::tearDown();

        $this->assertSame([], $faults, 'the stand-in for Stripe failed by itself');
    }

    public function test_it_is_the_gateway_in_use_where_its_keys_are_set(): void
    {
        $this->assertInstanceOf(StripeGateway::class, $this->gateway);
        $this->assertSame('stripe', $this->gateway->name());
        $this->assertSame('stripe', app(Gateways::class)->name());
        $this->assertSame('Stripe-Signature', $this->gateway->signatureHeader());
    }

    // Making a page ----------------------------------------------------------

    public function test_it_asks_for_a_page_exactly_as_documented(): void
    {
        $opened = $this->gateway->openCheckout($this->request(tax: TaxStrategy::None, email: 'buyer@example.test'));

        $this->assertStringStartsWith('cs_test_FAKE', $opened->reference);
        $this->assertStringStartsWith('https://checkout.stripe.com/', $opened->url);

        $sent = $this->stripe->requests[0];
        $this->assertSame(['POST', '/v1/checkout/sessions', 'co_the_first_key', StripeClient::API_VERSION, true], [$sent['method'], $sent['path'], $sent['key'], $sent['version'], $sent['authorised']]);

        parse_str($sent['body'], $form);
        $mark = SessionRequest::fingerprint('co_the_first_key');

        $this->assertSame([
            'mode' => 'payment',
            'ui_mode' => 'hosted_page',
            'client_reference_id' => '4827-1936',
            'metadata' => ['order' => '4827-1936', 'checkout' => $mark],
            'success_url' => 'https://shop.example.test/order/made-up-token',
            'cancel_url' => 'https://shop.example.test/cart',
            'expires_at' => (string) CarbonImmutable::parse('2026-12-07 10:31:00')->getTimestamp(),
            'submit_type' => 'pay',
            'adaptive_pricing' => ['enabled' => 'false'],
            'automatic_tax' => ['enabled' => 'false'],
            'customer_email' => 'buyer@example.test',
            'allowed_payment_method_types' => ['card'],
            'line_items' => [
                ['quantity' => '1', 'price_data' => ['currency' => 'usd', 'unit_amount' => '12000', 'product_data' => ['name' => 'Heron at first light', 'description' => 'Acrylic on river stone']]],
                ['quantity' => '2', 'price_data' => ['currency' => 'usd', 'unit_amount' => '4500', 'product_data' => ['name' => 'Print: Heron & reeds']]],
            ],
            'shipping_address_collection' => ['allowed_countries' => ['US']],
            'shipping_options' => [['shipping_rate_data' => ['type' => 'fixed_amount', 'display_name' => 'Shipping', 'fixed_amount' => ['amount' => '900', 'currency' => 'usd']]]],
            'payment_intent_data' => ['description' => 'Order 4827-1936', 'metadata' => ['order' => '4827-1936', 'checkout' => $mark]],
        ], $form);

        // The key itself goes nowhere but its header.
        $this->assertStringNotContainsString('co_the_first_key', $sent['body']);
        $this->assertStringNotContainsString('payment_method_types%5B0%5D=card&payment_method_types', $sent['body']);
    }

    public function test_tax_is_asked_of_stripe_only_where_the_site_says_so_and_then_on_top_of_every_price(): void
    {
        config(['shop.stripe.tax_code' => 'txcd_99999999']);
        $this->gateway = app(PaymentGateway::class);
        $this->gateway->openCheckout($this->request(tax: TaxStrategy::Gateway));

        parse_str($this->stripe->requests[0]['body'], $form);

        $this->assertSame(['enabled' => 'true'], $form['automatic_tax']);
        $this->assertSame('exclusive', $form['line_items'][0]['price_data']['tax_behavior']);
        $this->assertSame('exclusive', $form['line_items'][1]['price_data']['tax_behavior']);
        $this->assertSame('txcd_99999999', $form['line_items'][0]['price_data']['product_data']['tax_code']);
        $this->assertSame('exclusive', $form['shipping_options'][0]['shipping_rate_data']['tax_behavior']);
        $this->assertSame('txcd_92010001', $form['shipping_options'][0]['shipping_rate_data']['tax_code']);
    }

    public function test_the_same_request_asked_again_is_the_same_bytes_and_finds_the_same_page(): void
    {
        $first = $this->gateway->openCheckout($this->request());
        $this->travel(20)->seconds();
        $again = app(PaymentGateway::class)->openCheckout($this->request());

        $this->assertSame($first->reference, $again->reference);
        $this->assertSame($first->url, $again->url);
        $this->assertCount(1, $this->stripe->sessions);

        $posts = $this->stripe->requestsTo('POST', '#\A/v1/checkout/sessions\z#');
        $this->assertCount(2, $posts);
        $this->assertSame($posts[0]['body'], $posts[1]['body'], 'byte for byte');
        $this->assertSame($posts[0]['key'], $posts[1]['key']);
    }

    public function test_no_call_to_stripe_is_made_inside_a_database_transaction(): void
    {
        $levels = [];
        $this->stripe->instead = function (Request $request) use (&$levels) {
            $levels[] = DB::transactionLevel();

            return Http::response(['error' => ['type' => 'api_error', 'message' => 'made up']], 500);
        };
        $outside = DB::transactionLevel();

        try {
            $this->gateway->openCheckout($this->request());
        } catch (OutcomeUnknown) {
        }
        try {
            $this->gateway->facts('cs_test_FAKEnone');
        } catch (GatewayUnreachable) {
        }
        $this->gateway->close('cs_test_FAKEnone');

        $this->assertCount(3, $levels);
        $this->assertSame([$outside, $outside, $outside], $levels);
    }

    /**
     * @return array<string, array{0: int|string}>
     */
    public static function answersThatSettleNothing(): array
    {
        return [
            'no answer at all' => ['no_answer'],
            'carried out, the answer lost' => ['lost'],
            '500' => [500], '502' => [502], '503' => [503], '504' => [504],
            '409, another request with the key is running' => [409],
            '429, too many requests' => [429],
            '401' => [401], '403' => [403],
            '424' => [424],
        ];
    }

    #[DataProvider('answersThatSettleNothing')]
    public function test_an_answer_that_settles_nothing_is_unknown_never_refused(int|string $behaviour): void
    {
        $this->stripe->script('create', $behaviour);

        try {
            $this->gateway->openCheckout($this->request());
            $this->fail('It should not have answered.');
        } catch (OutcomeUnknown $unknown) {
            $this->assertStringNotContainsString('checkout.stripe.com', $unknown->getMessage());
        }

        // And asking again with the same key finds the one page, made then or now.
        $opened = $this->gateway->openCheckout($this->request());
        $this->assertCount(1, $this->stripe->sessions);
        $this->assertSame(array_key_first($this->stripe->sessions), $opened->reference);
    }

    public function test_an_answer_that_cannot_be_read_or_is_not_this_orders_page_is_unknown(): void
    {
        foreach ([
            Http::response('<html>bad gateway</html>', 200),
            Http::response('[]', 200),
            Http::response(['id' => 'cs_test_FAKEother', 'object' => 'checkout.session', 'client_reference_id' => 'another-order', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/pay/x'], 200),
            Http::response(['id' => 'cs_live_FAKEother', 'object' => 'checkout.session', 'client_reference_id' => '4827-1936', 'livemode' => true, 'url' => 'https://checkout.stripe.com/c/pay/x'], 200),
            Http::response(['id' => 'pi_test_FAKE', 'object' => 'payment_intent', 'client_reference_id' => '4827-1936', 'livemode' => false], 200),
            Http::response(['error' => ['type' => 'idempotency_error', 'message' => 'Keys for idempotent requests can only be used with the same parameters.']], 400),
            Http::response(['error' => ['type' => 'api_error', 'message' => 'made up']], 400),
            Http::response(['error' => 'not the documented shape'], 400),
            Http::response(['id' => 'cs_test_FAKE', 'object' => 'checkout.session'], 302),
        ] as $number => $answer) {
            $this->stripe->instead = fn () => $answer;

            try {
                $this->gateway->openCheckout($this->request());
                $this->fail("Answer {$number} should not have been trusted.");
            } catch (OutcomeUnknown) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_refusal_stands_only_once_stripe_lists_no_page_for_the_checkout(): void
    {
        // Asked to close in ten minutes: Stripe takes no less than thirty.
        $tooSoon = $this->request(closesAt: now()->addMinutes(10)->toImmutable());

        try {
            $this->gateway->openCheckout($tooSoon);
            $this->fail('It should have been refused.');
        } catch (CheckoutRefused $refused) {
            $this->assertSame(RefusalCode::ClosesTooSoon, $refused->why);
            $this->assertStringNotContainsString('checkout.stripe.com', $refused->getMessage());
        }

        $this->assertCount(0, $this->stripe->sessions);
        $this->assertSame(['POST', 'GET'], array_column($this->stripe->requests, 'method'), 'the refusal was checked against the list');

        $listed = $this->stripe->requests[1]['query'];
        $closesAt = $tooSoon->closesAt->getTimestamp();
        $this->assertSame(['limit' => '100', 'created' => ['gte' => (string) ($closesAt - 86400 - 600), 'lte' => (string) ($closesAt - 1800 + 600)]], $listed);
    }

    public function test_a_late_repeat_that_stripe_refuses_for_its_closing_time_finds_the_page_made_before(): void
    {
        // Undocumented: whether Stripe checks a repeated request before it
        // gives the remembered answer. The site is right either way.
        $this->stripe->validateBeforeReplay = true;
        $first = $this->gateway->openCheckout($this->request());

        $this->travel(5)->minutes();
        $again = $this->gateway->openCheckout($this->request());

        $this->assertSame($first->reference, $again->reference);
        $this->assertSame($first->url, $again->url);
        $this->assertCount(1, $this->stripe->sessions);
    }

    public function test_a_refusal_with_a_list_that_cannot_be_read_to_its_end_is_unknown(): void
    {
        $tooSoon = $this->request(closesAt: now()->addMinutes(10)->toImmutable());

        foreach ([500, 429, 'no_answer'] as $behaviour) {
            $this->stripe->script('list', $behaviour);

            try {
                $this->gateway->openCheckout($tooSoon);
                $this->fail('It should not have been settled.');
            } catch (OutcomeUnknown) {
                $this->addToAssertionCount(1);
            }
        }

        // More pages than the site reads through, made when this one's could have been.
        config(['shop.stripe.lookup_pages' => 2]);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:35:00'));
        for ($i = 0; $i < 201; $i++) {
            $this->gateway->openCheckout($this->request(key: 'co_other_'.$i, order: '1000-'.$i));
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00'));

        $this->expectException(OutcomeUnknown::class);
        app(PaymentGateway::class)->openCheckout($tooSoon);
    }

    /**
     * The review of Phase 5, L3: the confirmation of a refusal read
     * through a whole day of pages, so a busy day could make it give up
     * ("unknown") for ever. Only pages made since this checkout was first
     * written can be its page.
     */
    public function test_pages_made_before_this_checkout_was_written_do_not_blind_the_confirmation_of_a_refusal(): void
    {
        config(['shop.stripe.lookup_pages' => 2]);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 05:00:00'));
        for ($i = 0; $i < 201; $i++) {
            $this->gateway->openCheckout($this->request(key: 'co_earlier_'.$i, order: '2000-'.$i, closesAt: CarbonImmutable::parse('2026-12-07 05:35:00')));
        }

        // Written at 09:56, to close at 10:31; asked about at 10:10, too late for a new page.
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:10:00'));
        $request = $this->request(key: 'co_never_made', order: '3000-1', madeAt: CarbonImmutable::parse('2026-12-07 09:56:00'));

        try {
            app(PaymentGateway::class)->openCheckout($request);
            $this->fail('No page exists for it.');
        } catch (CheckoutRefused $refused) {
            $this->assertSame(RefusalCode::ClosesTooSoon, $refused->why);
        }

        $listed = $this->stripe->requestsTo('GET', '#/v1/checkout/sessions\z#');
        $query = end($listed)['query'] ?? [];
        $this->assertSame(CarbonImmutable::parse('2026-12-07 08:56:00')->getTimestamp(), (int) ($query['created']['gte'] ?? 0), 'an hour of slack before it was written, for a clock that is out');

        // A page that was made for it, in that stretch, is found.
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:57:00'));
        $made = $this->gateway->openCheckout($this->request(key: 'co_made', order: '3000-2', madeAt: CarbonImmutable::parse('2026-12-07 09:56:00')));
        $this->stripe->forgetKeys();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:10:00'));
        $this->assertSame($made->reference, app(PaymentGateway::class)->openCheckout($this->request(key: 'co_made', order: '3000-2', madeAt: CarbonImmutable::parse('2026-12-07 09:56:00')))->reference);
    }

    public function test_the_page_is_found_however_far_down_the_list_it_is(): void
    {
        $this->stripe->validateBeforeReplay = true;
        $first = $this->gateway->openCheckout($this->request());

        for ($i = 0; $i < 230; $i++) {
            $this->gateway->openCheckout($this->request(key: 'co_other_'.$i, order: '1000-'.$i));
        }

        $this->travel(5)->minutes();
        $again = $this->gateway->openCheckout($this->request());

        $this->assertSame($first->reference, $again->reference);
        $this->assertCount(3, $this->stripe->requestsTo('GET', '#\A/v1/checkout/sessions\z#'), 'three pages of a hundred');
    }

    public function test_once_its_time_has_passed_nothing_is_posted_and_only_the_list_is_asked(): void
    {
        // The call was carried out and its answer lost; then a day passes
        // and Stripe forgets the key.
        $this->stripe->script('create', 'lost');
        try {
            $this->gateway->openCheckout($this->request());
        } catch (OutcomeUnknown) {
        }
        $made = (string) array_key_first($this->stripe->sessions);

        $this->travel(25)->hours();
        $this->stripe->forgetKeys();
        $found = $this->gateway->openCheckout($this->request());

        $this->assertSame($made, $found->reference);
        $this->assertSame('', $found->url, 'a page that has closed has no address, and none is made up');
        $this->assertCount(1, $this->stripe->sessions, 'no second page was made');
        $this->assertCount(1, $this->stripe->requestsTo('POST', '#sessions\z#'));
    }

    public function test_once_its_time_has_passed_and_no_page_is_listed_it_was_never_made(): void
    {
        $this->stripe->script('create', 'no_answer');
        try {
            $this->gateway->openCheckout($this->request());
        } catch (OutcomeUnknown) {
        }

        $this->travel(32)->minutes();

        try {
            $this->gateway->openCheckout($this->request());
            $this->fail('It should have been refused.');
        } catch (CheckoutRefused $refused) {
            $this->assertSame(RefusalCode::NeverMade, $refused->why);
        }

        $this->assertCount(0, $this->stripe->sessions);

        // And if the list cannot be had, not even then.
        $this->stripe->script('list', 503);
        $this->expectException(OutcomeUnknown::class);
        $this->gateway->openCheckout($this->request());
    }

    public function test_nothing_to_pay_and_too_many_lines_are_refused_without_asking(): void
    {
        foreach ([
            [$this->request(lines: []), RefusalCode::NothingToPay],
            [$this->request(lines: [new CheckoutLine('A gift', 0, 1, null)], shipping: 0), RefusalCode::NothingToPay],
            [$this->request(lines: array_fill(0, 101, new CheckoutLine('One of many', 100, 1, null))), RefusalCode::Other],
        ] as [$request, $code]) {
            try {
                $this->gateway->openCheckout($request);
                $this->fail('It should have been refused.');
            } catch (CheckoutRefused $refused) {
                $this->assertSame($code, $refused->why);
            }
        }

        $this->assertSame([], $this->stripe->requests);
    }

    public function test_what_a_refusal_was_about_becomes_the_sites_own_word_and_stripes_sentence_is_cleaned(): void
    {
        $cases = [
            [['type' => 'invalid_request_error', 'param' => 'line_items[0][price_data][currency]', 'message' => 'Invalid currency: xyz'], RefusalCode::CurrencyNotAccepted],
            [['type' => 'invalid_request_error', 'param' => 'shipping_address_collection[allowed_countries][0]', 'message' => 'Invalid country'], RefusalCode::CountryNotAccepted],
            [['type' => 'invalid_request_error', 'code' => 'amount_too_small', 'message' => 'Amount must be at least 50 cents'], RefusalCode::NothingToPay],
            [['type' => 'invalid_request_error', 'code' => 'url_invalid', 'param' => 'success_url', 'message' => 'Not a valid URL: https://shop.example.test/order/made-up-token for buyer@example.test with sk_test_PLACEHOLDERabc'], RefusalCode::Other],
        ];

        foreach ($cases as [$error, $code]) {
            $this->stripe->instead = fn (Request $request) => $request->method() === 'POST'
                ? Http::response(['error' => $error], 400, ['Request-Id' => 'req_FAKE1'])
                : Http::response(['object' => 'list', 'data' => [], 'has_more' => false], 200);

            try {
                $this->gateway->openCheckout($this->request());
                $this->fail('It should have been refused.');
            } catch (CheckoutRefused $refused) {
                $this->assertSame($code, $refused->why);
                $this->assertStringNotContainsString('shop.example.test', $refused->getMessage());
                $this->assertStringNotContainsString('buyer@example.test', $refused->getMessage());
                $this->assertStringNotContainsString('sk_test_', $refused->getMessage());
            }
        }
    }

    // Facts ------------------------------------------------------------------

    public function test_an_open_page_is_open_unpaid_and_states_no_shipping_or_buyer_yet(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $facts = $this->gateway->facts($opened->reference);

        $this->assertSame([$opened->reference, CheckoutStatus::Open, false, '4827-1936', 'USD'], [$facts->reference, $facts->status, $facts->paid, $facts->orderReference, $facts->currency]);
        $this->assertSame(21000, $facts->subtotalCents);
        $this->assertNull($facts->shippingCents, 'not stated is not nothing');
        $this->assertNull($facts->customer);
        $this->assertNull($facts->paymentReference);
        $this->assertSame([], $facts->refunds);
        $this->assertFalse($facts->disputed);

        $asked = $this->stripe->requestsTo('GET', '#/v1/checkout/sessions/cs_#');
        $this->assertSame(['expand' => ['payment_intent.latest_charge']], $asked[0]['query']);
        $this->assertCount(0, $this->stripe->requestsTo('GET', '#/v1/refunds#'), 'no payment, no refunds to ask about');
    }

    public function test_a_paid_page_states_every_amount_the_payment_and_the_buyer(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $payment = $this->stripe->pay($opened->reference, taxCents: 1733);
        $facts = $this->gateway->facts($opened->reference);

        $this->assertSame(CheckoutStatus::Complete, $facts->status);
        $this->assertTrue($facts->paid);
        $this->assertSame([21000, 900, 1733, 23633], [$facts->subtotalCents, $facts->shippingCents, $facts->taxCents, $facts->totalCents]);
        $this->assertSame($payment, $facts->paymentReference);
        $this->assertNotNull($facts->customer);
        $this->assertSame(['buyer@example.test', 'Made Up Buyer', 'Made Up Recipient', '1 Made Up Road', 'Flat 2', 'Testville', 'CA', '00000', 'US'], [
            $facts->customer->email, $facts->customer->name, $facts->customer->shippingName, $facts->customer->line1, $facts->customer->line2,
            $facts->customer->city, $facts->customer->state, $facts->customer->postalCode, $facts->customer->country,
        ]);

        // By the payment's reference, the same.
        $this->assertEquals($facts, $this->gateway->factsByPayment($payment));
    }

    public function test_an_amount_that_is_missing_is_not_stated_and_never_nothing(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        foreach ([
            ['amount_subtotal' => null], ['amount_total' => null], ['shipping_cost' => null], ['total_details' => null],
            ['amount_total' => '23633'], ['amount_subtotal' => -1], ['total_details' => ['amount_discount' => 0, 'amount_shipping' => 900]],
            ['shipping_cost' => ['amount_total' => 900]], ['amount_total' => 236.33],
        ] as $wrong) {
            $this->stripe->pay($opened->reference, taxCents: 0, changes: $wrong);
            $facts = $this->gateway->facts($opened->reference);
            $field = array_key_first($wrong);

            $stated = match ($field) {
                'amount_subtotal' => $facts->subtotalCents,
                'amount_total' => $facts->totalCents,
                'shipping_cost' => $facts->shippingCents,
                'total_details' => $facts->taxCents,
            };

            $this->assertNull($stated, json_encode($wrong).' must be "not stated"');
            $this->assertTrue($facts->paid);
        }
    }

    public function test_a_session_without_currency_status_or_the_right_identifier_is_no_answer(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $good = $this->stripe->sessions[$opened->reference];

        foreach ([['currency' => null], ['currency' => ''], ['status' => 'something_new'], ['status' => null], ['object' => 'payment_link'], ['livemode' => true], ['id' => 'cs_test_FAKEanother']] as $wrong) {
            $this->stripe->sessions[$opened->reference] = [...$good, ...$wrong];

            try {
                $this->gateway->facts($opened->reference);
                $this->fail(json_encode($wrong).' should not have been read as facts.');
            } catch (GatewayUnreachable) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_no_such_page_is_not_found_and_anything_else_is_unreachable(): void
    {
        foreach (['cs_test_FAKEnone', 'not-a-reference', '', 'cs_test_../../v1/balance', 'pi_test_FAKE0001'] as $reference) {
            try {
                $this->gateway->facts($reference);
                $this->fail('There is no such page.');
            } catch (CheckoutNotFound) {
                $this->addToAssertionCount(1);
            }
            $this->assertSame(CloseResult::NotFound, $this->gateway->close($reference));
        }

        $opened = $this->gateway->openCheckout($this->request());

        foreach ([500, 503, 429, 409, 401, 403, 'no_answer'] as $behaviour) {
            $this->stripe->script('retrieve', $behaviour);

            try {
                $this->gateway->facts($opened->reference);
                $this->fail('It should not have answered.');
            } catch (GatewayUnreachable) {
                $this->addToAssertionCount(1);
            }
        }

        // A 404 that is not Stripe's "no such thing" (a proxy's, say) is not "not found".
        $this->stripe->instead = fn () => Http::response('<html>Not Found</html>', 404);
        $this->expectException(GatewayUnreachable::class);
        $this->gateway->facts($opened->reference);
    }

    public function test_refunds_are_every_refund_of_the_payment_in_the_sites_own_states(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $this->stripe->pay($opened->reference);
        $whole = $this->stripe->refund($opened->reference, 5000, 'succeeded');
        $pending = $this->stripe->refund($opened->reference, 1000, 'pending');
        $action = $this->stripe->refund($opened->reference, 1100, 'requires_action');
        $failed = $this->stripe->refund($opened->reference, 1200, 'failed');
        $cancelled = $this->stripe->refund($opened->reference, 1300, 'canceled');
        $unknown = $this->stripe->refund($opened->reference, 1400, 'a_status_of_the_future');

        $facts = $this->gateway->facts($opened->reference);
        $states = [];
        foreach ($facts->refunds as $refund) {
            $states[$refund->reference] = [$refund->amountCents, $refund->state];
        }

        $this->assertSame([
            $unknown => [1400, RefundState::Pending],
            $cancelled => [1300, RefundState::Cancelled],
            $failed => [1200, RefundState::Failed],
            $action => [1100, RefundState::Pending],
            $pending => [1000, RefundState::Pending],
            $whole => [5000, RefundState::Succeeded],
        ], $states);
        $this->assertSame(5000, $facts->refundedCents());

        // More than one page of them.
        for ($i = 0; $i < 120; $i++) {
            $this->stripe->refund($opened->reference, 1, 'succeeded');
        }
        $this->assertCount(126, $this->gateway->facts($opened->reference)->refunds);

        // Half a list is no list.
        $this->stripe->script('refunds', 500);
        try {
            $this->gateway->facts($opened->reference);
            $this->fail('Half the refunds are not the refunds.');
        } catch (GatewayUnreachable) {
        }

        config(['shop.stripe.lookup_pages' => 1]);
        $this->expectException(GatewayUnreachable::class);
        app(PaymentGateway::class)->facts($opened->reference);
    }

    public function test_a_dispute_is_stated(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $this->stripe->pay($opened->reference);
        $this->assertFalse($this->gateway->facts($opened->reference)->disputed);

        $this->stripe->dispute($opened->reference);
        $this->assertTrue($this->gateway->facts($opened->reference)->disputed);
    }

    public function test_complete_and_not_paid_is_stated_as_it_is_until_it_can_only_have_failed(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $this->stripe->completeUnpaid($opened->reference, 'processing');

        $facts = $this->gateway->facts($opened->reference);
        $this->assertSame([CheckoutStatus::Complete, false], [$facts->status, $facts->paid]);
        $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference));

        // Failed, and the page's own time not yet over: still as it is.
        $this->stripe->completeUnpaid($opened->reference, 'requires_payment_method', ['last_payment_error' => ['code' => 'payment_intent_payment_attempt_failed']]);
        $this->assertSame(CheckoutStatus::Complete, $this->gateway->facts($opened->reference)->status);
        $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference));

        $this->travel(32)->minutes();

        // Still being worked on after its time: kept.
        $this->stripe->completeUnpaid($opened->reference, 'processing');
        $this->assertSame(CheckoutStatus::Complete, $this->gateway->facts($opened->reference)->status);

        // Back at the start with no failure recorded: kept.
        $this->stripe->completeUnpaid($opened->reference, 'requires_payment_method');
        $this->assertSame(CheckoutStatus::Complete, $this->gateway->facts($opened->reference)->status);

        // Failed, and its time is over: closed and unpaid.
        foreach ([['requires_payment_method', ['last_payment_error' => ['code' => 'payment_intent_payment_attempt_failed']]], ['canceled', []]] as [$status, $changes]) {
            $this->stripe->completeUnpaid($opened->reference, $status, $changes);
            $facts = $this->gateway->facts($opened->reference);
            $this->assertSame([CheckoutStatus::Expired, false], [$facts->status, $facts->paid]);
            $this->assertSame(CloseResult::Closed, $this->gateway->close($opened->reference));
        }
    }

    public function test_a_page_that_says_expired_while_its_payment_says_otherwise_is_never_stated_as_closed(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $this->stripe->completeUnpaid($opened->reference, 'processing');
        $this->stripe->expire($opened->reference);

        $facts = $this->gateway->facts($opened->reference);
        $this->assertSame([CheckoutStatus::Complete, false], [$facts->status, $facts->paid]);
        $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference));

        $this->stripe->pay($opened->reference);
        $this->stripe->sessions[$opened->reference]['status'] = 'expired';
        $this->stripe->sessions[$opened->reference]['payment_status'] = 'unpaid';

        $facts = $this->gateway->facts($opened->reference);
        $this->assertSame([CheckoutStatus::Expired, true], [$facts->status, $facts->paid], 'money taken on a page that closed: for a person');
        $this->assertSame(CloseResult::AlreadyPaid, $this->gateway->close($opened->reference));
    }

    public function test_a_payment_that_was_for_another_amount_or_currency_than_the_page_says_is_believed_in_neither(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $payment = $this->stripe->pay($opened->reference);
        $this->assertSame([21900, 'USD'], [$this->gateway->facts($opened->reference)->totalCents, $this->gateway->facts($opened->reference)->currency]);

        foreach ([21000, null, '21900'] as $amount) {
            $this->stripe->intents[$payment]['amount'] = $amount;
            $this->assertNull($this->gateway->facts($opened->reference)->totalCents);
        }

        $this->stripe->intents[$payment]['amount'] = 21900;

        foreach (['eur', null] as $currency) {
            $this->stripe->intents[$payment]['currency'] = $currency;
            $this->assertSame('XXX', $this->gateway->facts($opened->reference)->currency);
        }

        // And the page naming another currency than the payment, the same.
        $this->stripe->intents[$payment]['currency'] = 'usd';
        $this->stripe->sessions[$opened->reference]['currency'] = 'eur';
        $this->assertSame('XXX', $this->gateway->facts($opened->reference)->currency);
    }

    public function test_the_order_a_page_is_for_is_never_guessed(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        $this->stripe->sessions[$opened->reference]['client_reference_id'] = null;
        $this->assertSame('4827-1936', $this->gateway->facts($opened->reference)->orderReference, 'from its metadata');

        $this->stripe->sessions[$opened->reference]['client_reference_id'] = '9999-0000';
        $this->assertSame('', $this->gateway->facts($opened->reference)->orderReference, 'two names are none');

        $this->stripe->sessions[$opened->reference]['metadata'] = [];
        $this->stripe->sessions[$opened->reference]['client_reference_id'] = null;
        $this->assertSame('', $this->gateway->facts($opened->reference)->orderReference);
    }

    public function test_facts_by_a_payment_stripe_does_not_know_or_that_was_not_made_on_a_page(): void
    {
        foreach (['pi_test_FAKEnone', 'ch_test_FAKE', 'nonsense'] as $payment) {
            try {
                $this->gateway->factsByPayment($payment);
                $this->fail('There is no such payment.');
            } catch (CheckoutNotFound) {
                $this->addToAssertionCount(1);
            }
        }

        $opened = $this->gateway->openCheckout($this->request());
        $payment = $this->stripe->pay($opened->reference);
        $this->stripe->sessions[$opened->reference]['payment_intent'] = null;

        try {
            $this->gateway->factsByPayment($payment);
            $this->fail('No page has that payment.');
        } catch (CheckoutNotFound) {
        }

        $this->stripe->script('list', 500);
        $this->expectException(GatewayUnreachable::class);
        $this->gateway->factsByPayment($payment);
    }

    // Closing ----------------------------------------------------------------

    public function test_closing_an_open_page_closes_it_and_closing_again_says_so_again(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        $this->assertSame(CloseResult::Closed, $this->gateway->close($opened->reference));
        $this->assertSame('expired', $this->stripe->sessions[$opened->reference]['status']);
        $this->assertSame(CheckoutStatus::Expired, $this->gateway->facts($opened->reference)->status);

        $sent = $this->stripe->requestsTo('POST', '#/expire\z#');
        $this->assertSame('/v1/checkout/sessions/'.$opened->reference.'/expire', $sent[0]['path']);

        // Stripe answers an error for a page already expired; the site asks which it is.
        $this->assertSame(CloseResult::Closed, $this->gateway->close($opened->reference));
    }

    public function test_closing_a_paid_page_says_it_was_paid(): void
    {
        $opened = $this->gateway->openCheckout($this->request());
        $this->stripe->pay($opened->reference);

        $this->assertSame(CloseResult::AlreadyPaid, $this->gateway->close($opened->reference));
        $this->assertSame('complete', $this->stripe->sessions[$opened->reference]['status']);
    }

    public function test_closing_never_throws_and_says_unknown_when_nothing_is_certain(): void
    {
        $opened = $this->gateway->openCheckout($this->request());

        foreach ([500, 503, 429, 409, 401, 403, 'no_answer'] as $behaviour) {
            $this->stripe->script('expire', $behaviour);
            $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference), (string) $behaviour);
        }

        // Carried out, the answer lost: unknown now, closed when asked again.
        $this->stripe->script('expire', 'lost');
        $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference));
        $this->assertSame(CloseResult::Closed, $this->gateway->close($opened->reference));

        // Refused, and then the question cannot be asked.
        $this->stripe->script('retrieve', 500);
        $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference));

        $this->stripe->instead = fn () => Http::response('<html>Not Found</html>', 404);
        $this->assertSame(CloseResult::Unknown, $this->gateway->close($opened->reference), 'a 404 that is not Stripe\'s is not "no such page"');
    }

    // Secrets ----------------------------------------------------------------

    public function test_no_key_secret_address_or_buyer_reaches_a_log_or_an_exception(): void
    {
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });

        $thrown = [];
        $collect = function (callable $ask) use (&$thrown): void {
            try {
                $ask();
            } catch (Throwable $e) {
                $thrown[] = $e->getMessage().' '.$e->getTraceAsString().' '.($e->getPrevious()?->getMessage() ?? '');
            }
        };

        $this->stripe->acceptedKey = 'sk_test_ANOTHERPLACEHOLDER';
        $collect(fn () => $this->gateway->openCheckout($this->request(email: 'buyer@example.test')));
        $collect(fn () => $this->gateway->facts('cs_test_FAKEnone'));
        $this->stripe->acceptedKey = FakeStripe::KEY;

        foreach ([500, 'no_answer', 409] as $behaviour) {
            $this->stripe->script('create', $behaviour);
            $collect(fn () => $this->gateway->openCheckout($this->request(key: 'co_secrets_'.$behaviour, email: 'buyer@example.test')));
        }

        $this->stripe->instead = fn () => Http::response(['error' => [
            'type' => 'invalid_request_error', 'code' => 'sk_test_PLACEHOLDERinacode', 'param' => 'https://checkout.stripe.com/c/pay/cs_test_FAKE#secret',
            'message' => 'Echoing sk_test_PLACEHOLDER and whsec_PLACEHOLDER and buyer@example.test and https://checkout.stripe.com/c/pay/cs_test_FAKE#secret',
        ]], 400, ['Request-Id' => 'sk_test_PLACEHOLDERinaheader']);
        $collect(fn () => app(PaymentGateway::class)->openCheckout($this->request(key: 'co_secrets_echo')));
        $collect(fn () => app(PaymentGateway::class)->facts('cs_test_FAKEnone'));
        $collect(fn () => app(PaymentGateway::class)->readMessage('{}', 't=1,v1='.str_repeat('a', 64)));

        $this->assertNotEmpty($thrown);
        $everything = implode("\n", [...$logged, ...$thrown, print_r($this->gateway, true), print_r(app(PaymentGateway::class), true), json_encode($this->gateway)]);

        foreach (['sk_test_', 'PLACEHOLDER', 'whsec_', 'buyer@example.test', 'checkout.stripe.com', 'Basic '] as $never) {
            $this->assertStringNotContainsString($never, $everything, $never);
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
        ?CarbonImmutable $closesAt = null,
        TaxStrategy $tax = TaxStrategy::None,
        ?string $email = null,
        ?CarbonImmutable $madeAt = null,
    ): CheckoutRequest {
        return new CheckoutRequest(
            idempotencyKey: $key,
            orderReference: $order,
            lines: $lines ?? [new CheckoutLine('Heron at first light', 12000, 1, 'Acrylic on river stone'), new CheckoutLine('Print: Heron & reeds', 4500, 2, null)],
            shippingCents: $shipping,
            currency: 'USD',
            allowedCountry: 'US',
            // Fixed for the whole test, as a checkout's own row fixes it.
            closesAt: $closesAt ?? CarbonImmutable::parse('2026-12-07 10:31:00'),
            successUrl: 'https://shop.example.test/order/made-up-token',
            cancelUrl: 'https://shop.example.test/cart',
            tax: $tax,
            customerEmail: $email,
            madeAt: $madeAt,
        );
    }
}
