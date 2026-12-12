<?php

namespace Tests\Feature\Studio;

use App\Enums\SettingKey;
use App\Http\Controllers\Studio\HomeController;
use App\Models\Artwork;
use App\Models\User;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_counts_the_drafts_and_lists_the_most_recently_changed(): void
    {
        $this->travelTo(now()->startOfMinute());

        $older = Artwork::factory()->create(['title' => 'Older draft']);
        $newer = Artwork::factory()->create(['title' => 'Newer draft']);
        $untitled = Artwork::factory()->create(['title' => '']);
        Artwork::factory()->published()->create(['title' => 'On the site']);
        Artwork::factory()->archived()->create(['title' => 'Hidden one']);
        Artwork::factory()->trashed()->create(['title' => 'In the trash']);

        Artwork::query()->whereKey($older->id)->update(['updated_at' => now()->subDays(3)]);
        Artwork::query()->whereKey($newer->id)->update(['updated_at' => now()->subHour()]);
        Artwork::query()->whereKey($untitled->id)->update(['updated_at' => now()->subMinutes(5)]);

        $this->actingAs(User::factory()->administrator()->create())
            ->get('/studio')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/home')
                ->where('drafts.count', 3)
                ->has('drafts.recent', 3)
                ->where('drafts.recent.0.title', 'Untitled piece')
                ->where('drafts.recent.0.hasTitle', false)
                ->where('drafts.recent.1.title', 'Newer draft')
                ->where('drafts.recent.1.changedAgo', '1 hour ago')
                ->where('drafts.recent.2.title', 'Older draft')
                ->where('drafts.recent.2.status', 'draft')
                ->where('drafts.recent.2.statusLabel', 'Draft')
                ->where('drafts.recent.2.changedAgo', '3 days ago'),
            );
    }

    public function test_home_lists_only_the_first_few_drafts_but_counts_them_all(): void
    {
        Artwork::factory()->count(HomeController::DRAFTS_SHOWN + 2)->create();

        $this->actingAs(User::factory()->editor()->create())
            ->get('/studio')
            ->assertInertia(fn (Assert $page) => $page
                ->where('drafts.count', HomeController::DRAFTS_SHOWN + 2)
                ->has('drafts.recent', HomeController::DRAFTS_SHOWN),
            );
    }

    public function test_home_says_there_are_no_drafts_when_there_are_none(): void
    {
        Artwork::factory()->published()->create();

        $this->actingAs(User::factory()->owner()->create())
            ->get('/studio')
            ->assertInertia(fn (Assert $page) => $page
                ->where('drafts.count', 0)
                ->where('drafts.recent', []),
            );
    }

    public function test_the_private_note_never_reaches_home(): void
    {
        $piece = Artwork::factory()->create(['private_note' => 'Bought the stone at the market']);

        $this->actingAs(User::factory()->editor()->create())
            ->get('/studio')
            ->assertDontSee('Bought the stone at the market')
            ->assertInertia(fn (Assert $page) => $page
                ->where('drafts.recent.0.id', $piece->id)
                ->missing('drafts.recent.0.private_note'),
            );
    }

    public function test_home_says_when_the_shop_is_on_and_the_site_has_no_contact_email(): void
    {
        $settings = app(SiteSettings::class);
        $administrator = User::factory()->administrator()->create();

        $says = fn (): mixed => $this->actingAs($administrator)->get('/studio')->assertOk()->viewData('page')['props']['settings'];

        // The shop off and no requests taken: nothing to say.
        $this->assertSame(['noContactEmail' => false, 'mailNotReady' => false], $says());

        // The shop on with no contact email: said. So with requests alone.
        $settings->setMany([SettingKey::ShopEnabled->value => true]);
        $this->assertSame(['noContactEmail' => true, 'mailNotReady' => false], $says());

        $settings->setMany([SettingKey::ShopEnabled->value => false, SettingKey::CommissionsEnabled->value => true]);
        $this->assertSame(['noContactEmail' => true, 'mailNotReady' => false], $says());

        // With an address: nothing to say.
        $settings->setMany([SettingKey::ShopEnabled->value => true, SettingKey::ContactEmail->value => 'studio.contact@example.com']);
        $this->assertSame(['noContactEmail' => false, 'mailNotReady' => false], $says());
    }

    public function test_on_the_live_site_home_says_when_the_hosts_mail_settings_are_not_fit_to_go_live(): void
    {
        $administrator = User::factory()->administrator()->create();
        $says = fn (): mixed => $this->actingAs($administrator)->get('/studio')->assertOk()->viewData('page')['props']['settings']['mailNotReady'];
        config(['site.target' => 'production', 'mail.default' => 'smtp', 'mail.mailers.smtp.url' => null, 'mail.mailers.smtp.host' => 'smtp.mailprovider.net', 'mail.from.address' => 'hello@example.com', 'mail.from.name' => 'Cornelia Hull']);

        // Outside production, development's own settings are not a fault.
        $this->assertFalse($says());

        $this->app->detectEnvironment(fn () => 'production');
        $this->assertTrue($says(), 'the framework’s example sender');

        config(['mail.from.address' => 'studio@corneliahull.com']);
        $this->assertFalse($says());

        // A site running as production that does not say which target it is (D-271).
        config(['site.target' => null]);
        $this->assertTrue($says(), 'no deployment target');
        config(['site.target' => 'production']);

        config(['mail.default' => 'log']);
        $this->assertTrue($says(), 'a mailer that only writes emails down');

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'mailpit']);
        $this->assertTrue($says(), 'development’s mail catcher');
    }

    public function test_home_says_it_only_to_someone_who_can_put_it_right(): void
    {
        app(SiteSettings::class)->setMany([SettingKey::ShopEnabled->value => true]);

        $this->actingAs(User::factory()->editor()->create())
            ->get('/studio')
            ->assertInertia(fn (Assert $page) => $page->where('settings', null));
    }
}
