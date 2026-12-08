<?php

namespace Tests\Support\Shop;

use App\Enums\PhotoState;
use App\Enums\SettingKey;
use App\Models\Artwork;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Checkout\CheckoutStart;
use App\Shop\Checkout\CheckoutSubmission;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartCheckout;
use App\Shop\Checkout\StartStatus;
use App\Support\SiteSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * For tests of buying: the shop turned on with the fake gateway, pieces
 * that can be bought, a visitor who presses "Pay", and the gateway's
 * messages delivered to the site's own address.
 *
 * openTheShop() also holds the shop to its rule that the gateway is never
 * called with a database transaction open (D-165): the fake gateway
 * refuses any call made deeper inside transactions than the test itself
 * runs at, and remembers each such call, and every test that uses this
 * trait fails at its end if there was one: so the rule is checked on
 * every gateway call a test causes, also where the shop caught the
 * refusal and went on.
 */
trait RunsTheShop
{
    /** Called by Laravel's TestCase for every test that uses this trait. */
    protected function setUpRunsTheShop(): void
    {
        FakeGateway::forgetTransactionViolations();
    }

    /**
     * The rule holds even where the shop swallowed the fake gateway's
     * refusal: most callers catch whatever a gateway call throws and
     * carry on (ReceiveMessage, Reconcile, Quotes::sweep()), so the
     * exception alone proves nothing. A test that breaks the rule on
     * purpose empties the list itself.
     */
    protected function tearDownRunsTheShop(): void
    {
        $violations = FakeGateway::transactionViolations();
        FakeGateway::forgetTransactionViolations();

        $this->assertSame([], $violations, 'The payment gateway was called with a database transaction open (D-165).');
    }

    protected function openTheShop(int $shippingCents = 1500): void
    {
        app(SiteSettings::class)->setMany([
            SettingKey::ShopEnabled->value => true,
            SettingKey::ShippingFlatCents->value => $shippingCents,
        ]);

        config([
            'shop.gateway' => 'fake',
            'shop.fake.max_transaction_level' => DB::transactionLevel(),
            'app.url' => 'https://shop.example.test',
        ]);
    }

    /**
     * An original on the site, for sale at a price, with one photograph
     * that can be shown.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function pieceForSale(int $priceCents = 12000, array $attributes = []): Artwork
    {
        $piece = Artwork::factory()->available($priceCents)->published()->create($attributes);
        Photograph::factory()->ready()->create(['artwork_id' => $piece->id, 'state' => PhotoState::Live]);

        return $piece->refresh();
    }

    protected function printOf(Artwork $piece, int $priceCents = 4500, ?int $stock = null, string $label = 'A4'): PrintOption
    {
        return PrintOption::factory()->for($piece)->create(['label' => $label, 'price_cents' => $priceCents, 'stock' => $stock]);
    }

    /**
     * A visitor presses "Pay".
     *
     * @param  list<LineRequest>  $lines
     */
    protected function pressPay(array $lines, ?string $key = null, ?int $shownShippingCents = null): CheckoutStart
    {
        return app(StartCheckout::class)->start(new CheckoutSubmission($key ?? (string) Str::uuid(), $lines, shownShippingCents: $shownShippingCents));
    }

    /**
     * An order whose payment page is open, waiting for its buyer.
     */
    protected function orderAtThePaymentPage(LineRequest ...$lines): Order
    {
        $start = $this->pressPay(array_values($lines));

        $this->assertSame(StartStatus::PayAt, $start->status);
        $this->assertNotNull($start->order);

        return $start->order;
    }

    protected function checkoutOf(Order $order): Checkout
    {
        return Checkout::query()->where('order_id', $order->id)->orderByDesc('id')->firstOrFail();
    }

    /** The gateway's reference for the order's payment page. */
    protected function referenceOf(Order $order): string
    {
        return (string) $this->checkoutOf($order)->gateway_reference;
    }

    /**
     * Deliver one of the fake gateway's messages to the site, signed now,
     * as its exact bytes.
     *
     * @return TestResponse<Response>
     */
    protected function deliver(int $messageId): TestResponse
    {
        $signed = Control::signed($messageId);

        return $this->postMessage($signed['body'], $signed['signature']);
    }

    /**
     * @return TestResponse<Response>
     */
    protected function postMessage(string $body, ?string $signature, string $gateway = 'fake'): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', FakeGateway::SIGNATURE_HEADER))] = $signature;
        }

        return $this->call('POST', "/payments/{$gateway}/messages", [], [], [], $server, $body);
    }
}
