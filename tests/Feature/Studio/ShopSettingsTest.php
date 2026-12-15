<?php

namespace Tests\Feature\Studio;

use App\Enums\SettingKey;
use App\Models\ActivityLogEntry;
use App\Models\Page;
use App\Models\User;
use App\Shop\ShopReadiness;
use App\Site\PublicPresenter;
use App\Support\SiteSettings;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The shop's part of Site settings (Phase 5 plan, section 3): the flat
 * shipping rate, the three policy pages, turning the shop on and off, and
 * the rule for when it may be on (App\Shop\ShopReadiness).
 */
class ShopSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->administrator()->create();
        $this->actingAs($this->admin);
        config(['shop.gateway' => 'fake']);
        // The address the studio's emails go to: without it the shop is advised against, or refused.
        app(SiteSettings::class)->set(SettingKey::ContactEmail, 'studio@example.test');
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function save(array $changes = []): TestResponse
    {
        return $this->from('/studio/site-settings')->put('/studio/site-settings', [
            'theme' => 'morning-mist', 'home_headline' => '', 'home_text' => '', 'contact_email' => 'studio@example.test',
            ...$changes,
        ]);
    }

    /**
     * @return array{0: Page, 1: Page, 2: Page}
     */
    private function policies(): array
    {
        return [
            Page::factory()->published()->create(['title' => 'Shipping']),
            Page::factory()->published()->create(['title' => 'Returns']),
            Page::factory()->published()->create(['title' => 'Privacy']),
        ];
    }

    public function test_the_screen_shows_the_shop_as_it_is_saved_and_her_pages_to_choose_from(): void
    {
        [$shipping] = $this->policies();
        Page::factory()->create(['title' => 'A draft']);
        Page::factory()->published()->trashed()->create(['title' => 'In the trash']);
        app(SiteSettings::class)->setMany([SettingKey::ShippingFlatCents->value => 1250, SettingKey::ShippingPolicyPage->value => $shipping->id]);

        $this->get('/studio/site-settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('shop', ['enabled' => false, 'shippingRate' => '12.50', 'shippingPage' => $shipping->id, 'returnsPage' => null, 'privacyPage' => null, 'commissions' => false, 'madeToOrder' => true])
            ->where('policyPages', fn ($pages) => collect($pages)->pluck('title')->all() === ['Privacy', 'Returns', 'Shipping'])
            ->where('shopChecks.blocking', [])
            ->where('shopChecks.policiesRequired', false)
            ->where('shopChecks.advice', ['There is no returns page or privacy page chosen that is on your site. Buyers are shown a link to each of these pages you choose; one that is not chosen is not linked.'])
            // The shop's are apart from the look, the home page and the email.
            ->has('settings', 5)
        );
    }

    public function test_the_shipping_rate_is_typed_in_dollars_and_stored_in_cents(): void
    {
        foreach (['15' => 1500, '12.50' => 1250, '$8' => 800, ' 1,200.5 ' => 120050, '0' => 0, '' => 0, '9999.99' => 999999] as $typed => $cents) {
            $this->save(['shipping_rate' => (string) $typed])->assertSessionHasNoErrors();
            $this->assertSame($cents, (new SiteSettings)->shippingFlatCents(), "typed: [{$typed}]");
        }

        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page->where('shop.shippingRate', '9999.99'));

        $refused = [
            'twelve' => 'The shipping rate must be a number, such as 15 or 12.50.',
            '-5' => 'The shipping rate must be a number, such as 15 or 12.50.',
            '12.505' => 'The shipping rate must be a number, such as 15 or 12.50.',
            '12,50' => 'Use a point before the cents, such as 12.50.',
            '10000' => 'The shipping rate must be 9,999.99 or less.',
            '1e3' => 'The shipping rate must be a number, such as 15 or 12.50.',
        ];

        foreach ($refused as $typed => $message) {
            $this->save(['shipping_rate' => (string) $typed])->assertRedirect('/studio/site-settings')->assertSessionHasErrors(['shipping_rate' => $message]);
        }

        $this->save(['shipping_rate' => ['15']])->assertSessionHasErrors(['shipping_rate']);
        $this->assertSame(999999, (new SiteSettings)->shippingFlatCents(), 'a refused rate changes nothing');
    }

    public function test_a_policy_page_is_one_of_her_pages_that_are_on_the_site(): void
    {
        [$shipping, $returns, $privacy] = $this->policies();
        $draft = Page::factory()->create(['title' => 'A draft']);
        $trashed = Page::factory()->published()->trashed()->create();
        $contact = Page::factory()->system('contact')->create();
        $contact->publish();

        $this->save(['shipping_policy_page' => $shipping->id, 'returns_policy_page' => (string) $returns->id, 'privacy_policy_page' => $privacy->id])->assertSessionHasNoErrors();

        $settings = new SiteSettings;
        $this->assertSame([$shipping->id, $returns->id, $privacy->id], [$settings->policyPageId(SettingKey::ShippingPolicyPage), $settings->policyPageId(SettingKey::ReturnsPolicyPage), $settings->policyPageId(SettingKey::PrivacyPolicyPage)]);

        foreach ([$draft->id, $trashed->id, $contact->id, 999999, 'about', -1] as $notOne) {
            $this->save(['returns_policy_page' => $notOne])->assertSessionHasErrors(['returns_policy_page' => 'Choose one of your pages that is on the site, or none.']);
        }

        $this->assertSame($returns->id, (new SiteSettings)->policyPageId(SettingKey::ReturnsPolicyPage));

        // None chosen clears it.
        $this->save(['returns_policy_page' => null])->assertSessionHasNoErrors();
        $this->assertNull((new SiteSettings)->policyPageId(SettingKey::ReturnsPolicyPage));
    }

    public function test_outside_production_the_shop_can_be_turned_on_without_policy_pages_and_off_again(): void
    {
        $this->save(['shop_enabled' => true, 'shipping_rate' => '15'])->assertSessionHasNoErrors();
        $this->assertTrue((new SiteSettings)->shopEnabled());

        $this->save(['shop_enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse((new SiteSettings)->shopEnabled());

        $this->save(['shop_enabled' => 'perhaps'])->assertSessionHasErrors(['shop_enabled' => 'The shop is either on or off.']);
    }

    public function test_the_shop_cannot_be_turned_on_where_no_payment_can_be_taken(): void
    {
        config(['shop.gateway' => 'stripe', 'shop.stripe.secret' => null]);
        // What it means for her, and then what is missing, in words that name no provider and no setting.
        $noKey = ShopReadiness::NO_GATEWAY.' '.ShopReadiness::FOR_THE_OWNER.' The payment provider\'s secret key is not set.';

        $this->save(['shop_enabled' => true])->assertRedirect('/studio/site-settings')->assertSessionHasErrors(['shop_enabled' => $noKey]);
        $this->assertFalse((new SiteSettings)->shopEnabled());

        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page->where('shopChecks.blocking', [$noKey]));

        // Turning it off is never refused.
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, true);
        $this->save(['shop_enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse((new SiteSettings)->shopEnabled());
    }

    public function test_in_production_the_shop_cannot_be_on_without_all_three_policy_pages(): void
    {
        [$shipping, $returns, $privacy] = $this->policies();
        $noPolicies = 'There is no shipping page, returns page or privacy page chosen that is on your site. The shop cannot be turned on without them.';
        $noPrivacy = 'There is no privacy page chosen that is on your site. The shop cannot be turned on without it.';
        $noProvider = ShopReadiness::NO_GATEWAY.' '.ShopReadiness::FOR_THE_OWNER.' No payment provider is set up for this site.';

        // The rule by itself: the policy pages are required in production, and only advised elsewhere.
        $this->assertSame([], app(ShopReadiness::class)->blocking(['privacy']));
        $this->assertFalse(app(ShopReadiness::class)->requiresPolicies());

        $this->app->detectEnvironment(fn () => 'production');

        try {
            // (In production a form is asked for its token; that is not what is tested here.)
            $this->withoutMiddleware(PreventRequestForgery::class);
            $readiness = app(ShopReadiness::class);

            $this->assertTrue($readiness->requiresPolicies());
            $this->assertSame([], $readiness->advice(['privacy']), 'in production it is a refusal, not advice');
            $this->assertContains($noPolicies, $readiness->blocking(['shipping', 'returns', 'privacy']));
            $this->assertContains($noPrivacy, $readiness->blocking(['privacy']));
            $this->assertNotContains($noPrivacy, $readiness->blocking([]));

            // Through the screen. Production here has no payment provider
            // set up, and the fake one does not exist there, so that is
            // said first, every time, with what is missing.
            $this->save(['shop_enabled' => true])->assertSessionHasErrors(['shop_enabled' => $noProvider.' '.$noPolicies]);
            $this->save(['shop_enabled' => true, 'shipping_policy_page' => $shipping->id, 'returns_policy_page' => $returns->id])
                ->assertSessionHasErrors(['shop_enabled' => $noProvider.' '.$noPrivacy]);
            $this->assertFalse((new SiteSettings)->shopEnabled());
            $this->assertNull((new SiteSettings)->policyPageId(SettingKey::ShippingPolicyPage), 'a refused save stores none of it');

            // The pages can be chosen while the shop is off.
            $this->save(['shipping_policy_page' => $shipping->id, 'returns_policy_page' => $returns->id, 'privacy_policy_page' => $privacy->id])->assertSessionHasNoErrors();
            $this->save(['shop_enabled' => true])->assertSessionHasErrors(['shop_enabled' => $noProvider]);

            // While it is on (however it came to be), a save that would
            // leave a policy unset is refused whole.
            app(SiteSettings::class)->set(SettingKey::ShopEnabled, true);
            $this->save(['shop_enabled' => true, 'privacy_policy_page' => null, 'shipping_rate' => '20'])->assertSessionHasErrors(['shop_enabled' => $noProvider.' '.$noPrivacy]);
            $this->assertSame($privacy->id, (new SiteSettings)->policyPageId(SettingKey::PrivacyPolicyPage));
            $this->assertSame(0, (new SiteSettings)->shippingFlatCents());

            // A chosen page taken off the site counts as missing.
            $privacy->refresh()->unpublish();
            $this->save(['shop_enabled' => true])->assertSessionHasErrors(['shop_enabled' => $noProvider.' '.$noPrivacy]);
            $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page->where('shopChecks.blocking', [$noProvider, $noPrivacy])->where('shopChecks.policiesRequired', true));

            // Turning it off is never refused.
            $this->save(['shop_enabled' => false, 'privacy_policy_page' => null])->assertSessionHasNoErrors();
            $this->assertFalse((new SiteSettings)->shopEnabled());
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    /**
     * The shop on with no contact email: a paid order is announced to
     * nobody (the studio's emails go to that address). Outside production
     * it is pointed out; in production the shop cannot be on without one.
     */
    public function test_the_shop_without_a_contact_email_is_pointed_out_and_in_production_refused(): void
    {
        $advice = 'The site has no contact email address, so nobody is emailed when an order is paid or a request arrives. Enter one under “Contact email” on this page.';
        $refusal = 'The site has no contact email address, so nobody would be emailed when an order is paid or a request arrives. Enter one under “Contact email” on this page. The shop cannot be turned on without it.';
        [$shipping, $returns, $privacy] = $this->policies();
        $pages = ['shipping_policy_page' => $shipping->id, 'returns_policy_page' => $returns->id, 'privacy_policy_page' => $privacy->id];

        // Elsewhere: allowed, and said on the screen while it is so.
        $this->save(['shop_enabled' => true, 'contact_email' => '', ...$pages])->assertSessionHasNoErrors();
        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page->where('shopChecks.blocking', [])->where('shopChecks.advice', [$advice]));

        $this->save(['contact_email' => 'studio@example.test'])->assertSessionHasNoErrors();
        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page->where('shopChecks.advice', []));

        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->withoutMiddleware(PreventRequestForgery::class);
            $readiness = app(ShopReadiness::class);

            $this->assertContains($refusal, $readiness->blocking([], hasContactEmail: false));
            $this->assertNotContains($refusal, $readiness->blocking([], hasContactEmail: true));
            $this->assertSame([], $readiness->advice([], hasContactEmail: false), 'in production it is a refusal, not advice');

            // Through the screen: taking the address away while the shop is on is refused whole.
            // (Production here has no payment provider set up, which is said first.)
            $noProvider = ShopReadiness::NO_GATEWAY.' '.ShopReadiness::FOR_THE_OWNER.' No payment provider is set up for this site.';
            $this->save(['shop_enabled' => true, 'contact_email' => ''])->assertSessionHasErrors(['shop_enabled' => $noProvider.' '.$refusal]);
            $this->assertSame('studio@example.test', (new SiteSettings)->contactEmail());

            // With the address it is not among the reasons.
            $this->save(['shop_enabled' => true, 'contact_email' => 'studio@example.test'])->assertSessionHasErrors(['shop_enabled' => $noProvider]);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_a_save_that_leaves_the_shop_out_leaves_it_as_it_is(): void
    {
        [$shipping] = $this->policies();
        app(SiteSettings::class)->setMany([SettingKey::ShopEnabled->value => true, SettingKey::ShippingFlatCents->value => 1500, SettingKey::ShippingPolicyPage->value => $shipping->id]);

        $this->save(['home_headline' => 'New words'])->assertSessionHasNoErrors();

        $settings = new SiteSettings;
        $this->assertSame([true, 1500, $shipping->id, 'New words'], [$settings->shopEnabled(), $settings->shippingFlatCents(), $settings->policyPageId(SettingKey::ShippingPolicyPage), $settings->homeHeadline()]);
    }

    public function test_changes_to_the_shop_are_logged_by_name(): void
    {
        [$shipping] = $this->policies();

        $this->save(['shop_enabled' => true, 'shipping_rate' => '12.50', 'shipping_policy_page' => $shipping->id]);
        $this->assertSame('Shipping page changed; Shop turned on; Shipping rate: $0.00 to $12.50', ActivityLogEntry::query()->latest('id')->firstOrFail()->summary);

        $before = ActivityLogEntry::query()->count();
        $this->save(['shop_enabled' => true, 'shipping_rate' => '12.5', 'shipping_policy_page' => (string) $shipping->id]);
        $this->assertSame($before, ActivityLogEntry::query()->count(), 'the same again is not a change');

        $this->save(['shop_enabled' => false, 'shipping_rate' => '12.50', 'shipping_policy_page' => $shipping->id]);
        $this->assertSame('Shop turned off', ActivityLogEntry::query()->latest('id')->firstOrFail()->summary);
    }

    public function test_the_shop_setting_is_what_shows_prices_on_the_site(): void
    {
        $this->assertFalse(PublicPresenter::showsPrices());

        $this->save(['shop_enabled' => true])->assertSessionHasNoErrors();
        $this->assertTrue(PublicPresenter::showsPrices());
        $this->assertNull(config('site.show_prices'), 'the old switch is gone');
    }

    public function test_an_editor_cannot_change_the_shop(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        $this->save(['shop_enabled' => true, 'shipping_rate' => '1'])->assertForbidden();
        $this->assertFalse((new SiteSettings)->shopEnabled());
    }
}
