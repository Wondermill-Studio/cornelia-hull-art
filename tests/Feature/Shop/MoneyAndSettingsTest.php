<?php

namespace Tests\Feature\Shop;

use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\Page;
use App\Shop\Money;
use App\Shop\OrderTotals;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * An order's amounts, worked out in one place, and the shop's settings
 * they depend on.
 */
class MoneyAndSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_totals_are_the_lines_plus_one_flat_shipping_plus_tax(): void
    {
        $totals = OrderTotals::of([
            ['quantity' => 1, 'unit_price_cents' => 12000],
            ['quantity' => 3, 'unit_price_cents' => 4599],
        ], Money::cents(900));

        $this->assertSame(25797, $totals->subtotal->cents);
        $this->assertSame(900, $totals->shipping->cents);
        $this->assertSame(0, $totals->tax->cents);
        $this->assertSame(26697, $totals->total->cents);
        $this->assertSame(
            ['subtotal_cents' => 25797, 'shipping_cents' => 900, 'tax_cents' => 0, 'total_cents' => 26697, 'currency' => 'USD'],
            $totals->toColumns(),
        );

        // Shipping is per order, not per line or per item.
        $one = OrderTotals::of([['quantity' => 1, 'unit_price_cents' => 100]], Money::cents(900));
        $many = OrderTotals::of(array_fill(0, 5, ['quantity' => 4, 'unit_price_cents' => 100]), Money::cents(900));
        $this->assertSame(900, $one->shipping->cents);
        $this->assertSame(900, $many->shipping->cents);
        $this->assertSame(2900, $many->total->cents);

        // The columns are an order's own.
        $order = Order::factory()->create($totals->toColumns());
        $this->assertSame(26697, $order->fresh()?->total_cents);
    }

    public function test_the_tax_the_gateway_charged_is_added_and_the_amount_before_tax_is_unchanged(): void
    {
        $totals = OrderTotals::of([['quantity' => 2, 'unit_price_cents' => 5000]], Money::cents(900));
        $taxed = $totals->withTax(Money::cents(763));

        $this->assertSame([10000, 900, 763, 11663], [$taxed->subtotal->cents, $taxed->shipping->cents, $taxed->tax->cents, $taxed->total->cents]);
        $this->assertSame(10900, $totals->total->cents, 'the first is not changed');
        $this->assertSame(11663, OrderTotals::of([['quantity' => 2, 'unit_price_cents' => 5000]], Money::cents(900), Money::cents(763))->total->cents);
    }

    public function test_totals_that_make_no_sense_are_refused(): void
    {
        $line = ['quantity' => 1, 'unit_price_cents' => 100];

        foreach ([
            'no lines' => fn () => OrderTotals::of([], Money::cents(900)),
            'no quantity' => fn () => OrderTotals::of([['quantity' => 0, 'unit_price_cents' => 100]], Money::zero()),
            'a negative price' => fn () => OrderTotals::of([['quantity' => 1, 'unit_price_cents' => -1]], Money::zero()),
            'negative shipping' => fn () => OrderTotals::of([$line], Money::cents(-1)),
            'negative tax' => fn () => OrderTotals::of([$line], Money::zero(), Money::cents(-1)),
            'negative tax later' => fn () => OrderTotals::of([$line], Money::zero())->withTax(Money::cents(-1)),
            'more than can be recorded' => fn () => OrderTotals::of([['quantity' => 3, 'unit_price_cents' => 2_000_000_000]], Money::zero()),
        ] as $case => $attempt) {
            try {
                $attempt();
                $this->fail("Totals with {$case} were accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // A free line is allowed; an order of nothing but free things is the gateway's to refuse.
        $this->assertSame(900, OrderTotals::of([['quantity' => 1, 'unit_price_cents' => 0]], Money::cents(900))->total->cents);
    }

    public function test_the_shop_is_off_and_shipping_is_nothing_until_set(): void
    {
        $settings = new SiteSettings;

        $this->assertFalse($settings->shopEnabled());
        $this->assertSame(0, $settings->shippingFlatCents());
        foreach ([SettingKey::ShippingPolicyPage, SettingKey::ReturnsPolicyPage, SettingKey::PrivacyPolicyPage] as $key) {
            $this->assertNull($settings->policyPageId($key));
        }
        $this->assertFalse(config('site.defaults.shop_enabled'));
        $this->assertSame(0, DB::table('settings')->count());
    }

    public function test_the_flat_rate_of_site_settings_is_the_shipping_of_an_order(): void
    {
        $settings = new SiteSettings;
        $settings->set(SettingKey::ShippingFlatCents, 1250);
        $line = [['quantity' => 1, 'unit_price_cents' => 4000]];

        $totals = OrderTotals::withFlatShipping($line, new SiteSettings);
        $this->assertSame([4000, 1250, 5250], [$totals->subtotal->cents, $totals->shipping->cents, $totals->total->cents]);

        // A later change of the rate changes later orders only: totals are
        // worked out when asked for, and an order stores its own.
        $settings->set(SettingKey::ShippingFlatCents, '0');
        $this->assertSame(4000, OrderTotals::withFlatShipping($line, new SiteSettings)->total->cents);
        $this->assertSame(5250, $totals->total->cents);
    }

    public function test_the_shops_settings_are_stored_as_text_and_checked(): void
    {
        $settings = new SiteSettings;
        $page = Page::factory()->create();

        $settings->setMany([
            'shop_enabled' => true,
            'shipping_flat_cents' => ' 900 ',
            'shipping_policy_page' => $page->id,
            'returns_policy_page' => (string) $page->id,
            'privacy_policy_page' => null,
        ]);

        $fresh = new SiteSettings;
        $this->assertTrue($fresh->shopEnabled());
        $this->assertSame(900, $fresh->shippingFlatCents());
        $this->assertSame($page->id, $fresh->policyPageId(SettingKey::ShippingPolicyPage));
        $this->assertSame($page->id, $fresh->policyPageId(SettingKey::ReturnsPolicyPage));
        $this->assertNull($fresh->policyPageId(SettingKey::PrivacyPolicyPage));
        $this->assertSame('"1"', DB::table('settings')->where('key', 'shop_enabled')->value('value'));
        $this->assertSame('"900"', DB::table('settings')->where('key', 'shipping_flat_cents')->value('value'));

        $settings->set('shop_enabled', false);
        $settings->set('shipping_flat_cents', null);
        $settings->set('shipping_policy_page', '');
        $this->assertFalse((new SiteSettings)->shopEnabled());
        $this->assertSame(0, (new SiteSettings)->shippingFlatCents());
        $this->assertNull((new SiteSettings)->policyPageId(SettingKey::ShippingPolicyPage));

        foreach ([
            ['shop_enabled', 'yes'], ['shop_enabled', 2],
            ['shipping_flat_cents', '9.00'], ['shipping_flat_cents', -1], ['shipping_flat_cents', '$9'],
            ['shipping_flat_cents', SettingKey::SHIPPING_MAX_CENTS + 1], ['shipping_flat_cents', 9.5], ['shipping_flat_cents', ['900']],
            ['returns_policy_page', 'returns'], ['returns_policy_page', 0], ['returns_policy_page', -3],
        ] as [$key, $value]) {
            try {
                $settings->set($key, $value);
                $this->fail("The setting {$key} accepted ".json_encode($value).'.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, (new SiteSettings)->shippingFlatCents(), 'a refused value stores nothing');
        $settings->set('shipping_flat_cents', SettingKey::SHIPPING_MAX_CENTS);
        $this->assertSame(999_999, (new SiteSettings)->shippingFlatCents());

        $this->expectException(InvalidArgumentException::class);
        $settings->policyPageId(SettingKey::Theme);
    }

    public function test_the_settings_that_were_there_behave_as_before(): void
    {
        $settings = new SiteSettings;

        $settings->set('home_headline', '  Quiet   things ');
        $this->assertSame('Quiet things', (new SiteSettings)->homeHeadline());
        $this->assertTrue(SettingKey::HomeHeadline->isOptional());
        $this->assertFalse(SettingKey::Theme->isOptional());
        $this->assertFalse(SettingKey::ShopEnabled->isOptional());
        $this->assertTrue(SettingKey::ReturnsPolicyPage->isOptional());
    }
}
