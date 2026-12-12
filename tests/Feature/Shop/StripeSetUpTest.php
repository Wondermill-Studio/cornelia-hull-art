<?php

namespace Tests\Feature\Shop;

use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Fake\FakeGateway;
use App\Payments\Gateways;
use App\Payments\PaymentGateway;
use App\Payments\Stripe\Redact;
use App\Payments\Stripe\StripeClient;
use App\Payments\Stripe\StripeConfig;
use App\Payments\Stripe\StripeGateway;
use App\Shop\ShopReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Shop\FakeStripe;
use Tests\TestCase;

/**
 * Which keys the site will work with, where; what it says when it will
 * not; and the command that checks the set-up (shop:check-gateway). Every
 * key here is a placeholder that is no key (docs/stripe.md).
 */
class StripeSetUpTest extends TestCase
{
    use RefreshDatabase;

    private const LIVE_KEY = 'sk_live_PLACEHOLDER';

    /**
     * @param  array<string, mixed>  $settings
     */
    private function set(array $settings, string $environment = 'testing'): void
    {
        $this->app['env'] = $environment;
        // Production here is the live site's target (D-271); staging's own rules are in DeploymentTargetTest.
        config(['site.target' => $environment === 'production' ? 'production' : 'development', 'shop.gateway' => null, 'shop.stripe.secret' => null, 'shop.stripe.mode' => null, 'shop.stripe.webhook_secret' => FakeStripe::WEBHOOK_SECRET, 'shop.stripe.webhook_secret_previous' => null, ...$settings]);
    }

    private function refusal(): GatewayNotAvailable
    {
        try {
            app(PaymentGateway::class);
        } catch (GatewayNotAvailable $why) {
            $this->assertFalse(app(ShopReadiness::class)->canTakePayment());

            return $why;
        }

        $this->fail('A gateway was to be had.');
    }

    public function test_outside_production_only_test_keys_are_accepted(): void
    {
        foreach (['local', 'testing', 'e2e', 'staging'] as $environment) {
            foreach ([FakeStripe::KEY, 'rk_test_PLACEHOLDER'] as $key) {
                $this->set(['shop.stripe.secret' => $key], $environment);
                $this->assertInstanceOf(StripeGateway::class, app(PaymentGateway::class));
                $this->assertTrue(app(ShopReadiness::class)->canTakePayment());

                $this->set(['shop.stripe.secret' => $key, 'shop.stripe.mode' => 'Test'], $environment);
                $this->assertInstanceOf(StripeGateway::class, app(PaymentGateway::class));
            }

            foreach ([self::LIVE_KEY, 'rk_live_PLACEHOLDER'] as $key) {
                foreach ([null, 'test', 'live'] as $mode) {
                    $this->set(['shop.stripe.secret' => $key, 'shop.stripe.mode' => $mode], $environment);
                    $this->assertStringContainsString('not production', $this->refusal()->getMessage());
                }
            }

            $this->set(['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.mode' => 'live'], $environment);
            $this->assertStringContainsString('not production', $this->refusal()->getMessage());
        }
    }

    public function test_in_production_the_mode_must_be_stated_and_the_key_must_be_of_it(): void
    {
        // Staging runs as production, with test keys, and says so.
        $this->set(['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.mode' => 'test'], 'production');
        $this->assertInstanceOf(StripeGateway::class, app(PaymentGateway::class));

        // The live site, once live payments are authorised.
        $this->set(['shop.stripe.secret' => self::LIVE_KEY, 'shop.stripe.mode' => 'live'], 'production');
        $this->assertInstanceOf(StripeGateway::class, app(PaymentGateway::class));

        // Not stated: neither kind of key is used.
        foreach ([FakeStripe::KEY, self::LIVE_KEY] as $key) {
            $this->set(['shop.stripe.secret' => $key], 'production');
            $this->assertStringContainsString('STRIPE_MODE must say outright', $this->refusal()->getMessage());
        }

        // Stated, and the key is of the other kind.
        $this->set(['shop.stripe.secret' => self::LIVE_KEY, 'shop.stripe.mode' => 'test'], 'production');
        $this->assertStringContainsString('A live key is never used where test payments are meant', $this->refusal()->getMessage());

        $this->set(['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.mode' => 'live'], 'production');
        $this->assertStringContainsString('A test key is never used where real payments are meant', $this->refusal()->getMessage());
    }

    public function test_what_is_missing_or_wrong_is_said_and_nothing_falls_back_to_the_fake_gateway(): void
    {
        foreach ([
            [['shop.gateway' => 'stripe'], 'STRIPE_SECRET'],
            [['shop.stripe.secret' => 'pk_test_PLACEHOLDER'], 'not a Stripe secret or restricted key'],
            [['shop.stripe.secret' => 'whsec_PLACEHOLDER'], 'not a Stripe secret or restricted key'],
            [['shop.stripe.secret' => 'a password'], 'not a Stripe secret or restricted key'],
            [['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.mode' => 'sandbox'], 'STRIPE_MODE must be'],
            [['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.webhook_secret' => null], 'STRIPE_WEBHOOK_SECRET'],
            [['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.webhook_secret' => '  '], 'STRIPE_WEBHOOK_SECRET'],
            // The previous secret alone is not the secret.
            [['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.webhook_secret' => null, 'shop.stripe.webhook_secret_previous' => 'whsec_OLDPLACEHOLDER'], 'STRIPE_WEBHOOK_SECRET'],
        ] as [$settings, $says]) {
            $this->set($settings);
            $why = $this->refusal();

            $this->assertStringContainsString($says, $why->getMessage());
            $this->assertSame('stripe', app(Gateways::class)->name());

            // In plain words for the screen: no provider's name, no setting's, no key.
            $this->assertNotNull($why->inPlainWords);
            $this->assertDoesNotMatchRegularExpression('/stripe|STRIPE_|_test_|_live_|whsec|webhook/i', $why->inPlainWords);
            $this->assertStringNotContainsString('PLACEHOLDER', $why->getMessage());

            $blocking = app(ShopReadiness::class)->blocking([]);
            $this->assertContains(ShopReadiness::NO_GATEWAY.' '.ShopReadiness::FOR_THE_OWNER.' '.$why->inPlainWords, $blocking);
        }
    }

    public function test_the_fake_gateway_is_never_had_in_production_whatever_the_keys(): void
    {
        foreach ([[], ['shop.gateway' => 'fake'], ['shop.gateway' => 'fake', 'shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.mode' => 'test']] as $settings) {
            $this->set($settings, 'production');
            $this->assertStringContainsString('cannot be used in production', $this->refusal()->getMessage());
        }

        // And with Stripe wrongly set up there, it is not what is used instead.
        $this->set(['shop.stripe.secret' => FakeStripe::KEY], 'production');
        $this->assertNotInstanceOf(FakeGateway::class, rescue(fn () => app(PaymentGateway::class), null, false));
    }

    public function test_the_settings_never_show_their_secrets(): void
    {
        $this->set(['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.webhook_secret_previous' => 'whsec_OLDPLACEHOLDER']);
        $config = StripeConfig::from(config(), false);

        $this->assertSame(FakeStripe::KEY, $config->secret());
        $this->assertSame([FakeStripe::WEBHOOK_SECRET, 'whsec_OLDPLACEHOLDER'], $config->webhookSecrets());

        ob_start();
        var_dump($config, new StripeGateway($config), new StripeClient($config));
        $shown = ob_get_clean().print_r($config, true).json_encode($config).json_encode(new StripeGateway($config));

        $this->assertStringNotContainsString('PLACEHOLDER', $shown);
        $this->assertStringNotContainsString('whsec_', $shown);
        $this->assertStringNotContainsString('sk_test_', $shown);
    }

    public function test_text_from_stripe_is_cleaned_before_it_is_kept_anywhere(): void
    {
        $this->assertSame(
            'key [key] and [key] and [key] and [key], secret [secret], page [address] of [email] and more',
            Redact::text("key sk_test_PLACEHOLDERabc123 and rk_live_PLACEHOLDER and pk_test_PLACEHOLDER and sk_test_***********DER, secret whsec_PLACEHOLDER+/=, page https://checkout.stripe.com/c/pay/cs_test_FAKE#fragment of buyer@example.test\n\tand more"),
        );
        $this->assertSame(301, mb_strlen(Redact::text(str_repeat('é', 5000))));
        $this->assertSame('', Redact::text(null));

        foreach (['cs_test_FAKE0001', 'pi_test_FAKE', 're_FAKE1', 'evt_test_FAKE', 'req_FAKE'] as $id) {
            $this->assertSame($id, Redact::id($id));
        }

        foreach ([FakeStripe::KEY, 'rk_live_PLACEHOLDER', 'pk_test_PLACEHOLDER', FakeStripe::WEBHOOK_SECRET, 'cs_test_../x', 'cs test', '', null, 12, ['cs_test_FAKE'], str_repeat('a', 10).'_'.str_repeat('b', 200)] as $not) {
            $this->assertNull(Redact::id($not));
        }
    }

    public function test_every_call_carries_the_key_the_version_and_time_limits_and_follows_no_redirect(): void
    {
        $this->set(['shop.stripe.secret' => FakeStripe::KEY, 'shop.gateway_timeouts.connect_seconds' => 2, 'shop.gateway_timeouts.total_seconds' => 7]);
        $seen = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen[] = [$request->method(), $request->url(), $request->header('Authorization')[0] ?? null, $request->header('Stripe-Version')[0] ?? null,
                $request->header('Content-Type')[0] ?? null, $request->header('Idempotency-Key')[0] ?? null, $request->body(),
                $options['connect_timeout'] ?? null, $options['timeout'] ?? null, $options['allow_redirects'] ?? null];

            return Http::response(['object' => 'list', 'data' => [], 'has_more' => false], 200, ['Location' => 'https://elsewhere.example.test/']);
        });

        $client = new StripeClient(StripeConfig::from(config(), false));
        $client->get('/v1/checkout/sessions', [['limit', '1'], ['expand[0]', 'data.payment_intent']]);
        $client->post('/v1/checkout/sessions', [['mode', 'payment'], ['line_items[0][price_data][product_data][name]', 'Heron & reeds: 100% é']], 'co_key');
        $client->post('/v1/checkout/sessions/cs_test_FAKE/expire', []);

        $basic = 'Basic '.base64_encode(FakeStripe::KEY.':');
        $this->assertSame([
            ['GET', 'https://api.stripe.com/v1/checkout/sessions?limit=1&expand%5B0%5D=data.payment_intent', $basic, '2026-11-18.endive', null, null, '', 2, 7, false],
            ['POST', 'https://api.stripe.com/v1/checkout/sessions', $basic, '2026-11-18.endive', 'application/x-www-form-urlencoded', 'co_key',
                'mode=payment&line_items%5B0%5D%5Bprice_data%5D%5Bproduct_data%5D%5Bname%5D=Heron%20%26%20reeds%3A%20100%25%20%C3%A9', 2, 7, false],
            ['POST', 'https://api.stripe.com/v1/checkout/sessions/cs_test_FAKE/expire', $basic, '2026-11-18.endive', 'application/x-www-form-urlencoded', null, '', 2, 7, false],
        ], $seen);
    }

    // shop:check-gateway -------------------------------------------------------

    public function test_the_check_reports_the_set_up_and_prints_no_secret(): void
    {
        $this->set(['shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.webhook_secret_previous' => 'whsec_OLDPLACEHOLDER', 'app.url' => 'https://shop.example.test']);
        $stripe = FakeStripe::install();

        $this->artisan('shop:check-gateway')
            ->expectsOutputToContain('Payment gateway in use: stripe')
            ->expectsOutputToContain('UNVERIFIED')
            ->expectsOutputToContain('Mode this site states: test')
            ->expectsOutputToContain('Signing secrets for messages: 2 set')
            ->expectsOutputToContain('API version sent with every call: 2026-11-18.endive')
            ->expectsOutputToContain('The key was accepted')
            ->expectsOutputToContain('API version Stripe answered with: 2026-11-18.endive')
            ->expectsOutputToContain('the same second')
            ->expectsOutputToContain('Mode Stripe answered in: test')
            ->expectsOutputToContain('https://shop.example.test/payments/stripe/messages')
            ->doesntExpectOutputToContain('PLACEHOLDER')
            ->doesntExpectOutputToContain('whsec_')
            ->doesntExpectOutputToContain('sk_test_')
            ->assertSuccessful();

        // It only read.
        $this->assertSame(['GET /v1/checkout/sessions', 'GET /v1/balance'], array_map(fn (array $r): string => $r['method'].' '.$r['path'], $stripe->requests));
        $this->assertSame([], $stripe->faults);
    }

    public function test_the_check_says_what_is_wrong(): void
    {
        // Not set up at all.
        $this->set(['shop.gateway' => 'stripe']);
        $this->artisan('shop:check-gateway')->expectsOutputToContain('STRIPE_SECRET')->assertFailed();

        $this->set(['shop.stripe.secret' => FakeStripe::KEY]);
        $stripe = FakeStripe::install();

        // Cannot be reached.
        $stripe->script('list', 'no_answer');
        $this->artisan('shop:check-gateway')->expectsOutputToContain('could not be reached')->assertFailed();

        // The key is not accepted; what Stripe says of it is shown without the key.
        $stripe->acceptedKey = 'sk_test_ANOTHERPLACEHOLDER';
        $this->artisan('shop:check-gateway')->expectsOutputToContain('The key was not accepted')->doesntExpectOutputToContain('sk_test_')->assertFailed();
        $stripe->acceptedKey = FakeStripe::KEY;

        // A restricted key without the permission.
        $stripe->script('list', 403);
        $this->artisan('shop:check-gateway')->expectsOutputToContain('may not read payment pages')->assertFailed();

        // The clocks differ.
        $stripe->instead = fn () => Http::response(['object' => 'list', 'data' => [], 'has_more' => false, 'livemode' => false], 200, [
            'Date' => now()->subMinutes(3)->utc()->format('D, d M Y H:i:s').' GMT', 'Stripe-Version' => '2026-11-18.endive',
        ]);
        $this->artisan('shop:check-gateway')->expectsOutputToContain('180 s ahead')->expectsOutputToContain('set the server\'s clock')->assertFailed();

        // A smaller difference is not a fault, and is still said (the review of Phase 5, L2).
        $stripe->instead = fn () => Http::response(['object' => 'list', 'data' => [], 'has_more' => false, 'livemode' => false], 200, [
            'Date' => now()->subSeconds(30)->utc()->format('D, d M Y H:i:s').' GMT', 'Stripe-Version' => '2026-11-18.endive',
        ]);
        $this->artisan('shop:check-gateway')->expectsOutputToContain('30 s ahead')
            ->expectsOutputToContain('check that the server keeps its clock set by itself')->doesntExpectOutputToContain('set the server\'s clock.');

        // Another version answers, and the other mode.
        $stripe->instead = fn () => Http::response(['object' => 'list', 'data' => [], 'has_more' => false, 'livemode' => true], 200, [
            'Date' => now()->utc()->format('D, d M Y H:i:s').' GMT', 'Stripe-Version' => '2020-01-01',
        ]);
        $this->artisan('shop:check-gateway')
            ->expectsOutputToContain('not the version the site asked for')
            ->expectsOutputToContain('not the mode this site states')
            ->assertFailed();
    }

    public function test_the_check_with_the_fake_gateway_reaches_for_nothing(): void
    {
        Http::preventStrayRequests();
        $this->set([]);
        $this->artisan('shop:check-gateway')->expectsOutputToContain('Payment gateway in use: fake')->assertSuccessful();

        $this->set([], 'production');
        $this->artisan('shop:check-gateway')->expectsOutputToContain('cannot be used in production')->assertFailed();

        $this->set(['shop.gateway' => 'paypal']);
        $this->artisan('shop:check-gateway')->expectsOutputToContain('does not exist')->assertFailed();
    }
}
