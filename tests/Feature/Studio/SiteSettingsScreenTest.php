<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\Setting;
use App\Models\User;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Site settings screen (work package 10): what it shows, what saving does
 * and refuses, how the chosen theme reaches the public pages, and what the
 * activity log is told. The subjects on the same screen are in
 * SubjectsTest. Who may reach it is also in Access\StudioRouteAccessTest.
 */
class SiteSettingsScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->administrator()->create();
        $this->actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function form(array $changes = []): array
    {
        return [
            'theme' => 'morning-mist',
            'home_headline' => '',
            'home_text' => '',
            'contact_email' => '',
            ...$changes,
        ];
    }

    public function test_it_shows_the_five_themes_the_saved_values_and_the_limits(): void
    {
        app(SiteSettings::class)->setMany([
            'theme' => 'blue-hour',
            'home_headline' => 'Quiet things',
            'contact_email' => 'cornelia@example.com',
        ]);

        $this->get('/studio/site-settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/site-settings')
                ->where('settings', [
                    'theme' => 'blue-hour',
                    'darkTheme' => 'blue-hour',
                    'homeHeadline' => 'Quiet things',
                    'homeText' => '',
                    'contactEmail' => 'cornelia@example.com',
                ])
                ->has('themes', 5)
                ->where('themes.0.slug', 'morning-mist')
                ->where('themes.0.headline', 'Stillness, painted on stone')
                ->where('themes.1.headline', 'Quiet water, painted on stone')
                ->where('themes.2.headline', 'First light over quiet water')
                ->where('themes.3.headline', 'Small wild worlds, painted on stone')
                ->where('themes.4.headline', 'Where the evening light lingers')
                ->where('themes.4.scheme', 'dark')
                ->where('themes.4.picture', asset('themes/blue-hour/hero.webp'))
                ->where('canPreview', true)
                ->where('limits.homeHeadline', 100)
                ->where('limits.homeText', 600)
                ->where('limits.subjectName', 60)
            );
    }

    public function test_the_screen_offers_no_preview_link_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get('/studio/site-settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canPreview', false));
    }

    public function test_saving_stores_every_value_and_the_site_reads_them_back(): void
    {
        $this->put('/studio/site-settings', $this->form([
            'theme' => 'birch-shore',
            'home_headline' => '  Little worlds  ',
            'home_text' => "A few words.\nA second line.",
            'contact_email' => 'cornelia@example.com',
        ]))->assertRedirect('/studio/site-settings');

        $settings = new SiteSettings;
        $this->assertSame('birch-shore', $settings->theme());
        $this->assertSame('Little worlds', $settings->homeHeadline());
        $this->assertSame("A few words.\nA second line.", $settings->homeText());
        $this->assertSame('cornelia@example.com', $settings->contactEmail());
    }

    public function test_the_look_for_dark_devices_is_saved_cleared_and_logged(): void
    {
        $this->put('/studio/site-settings', $this->form(['dark_theme' => '']))->assertSessionHasNoErrors();
        $this->assertNull((new SiteSettings)->darkTheme());
        $this->assertSame('Look for dark devices: the same as everyone', ActivityLogEntry::query()->latest('id')->first()->summary);
        $this->get('/studio/site-settings')
            ->assertInertia(fn (Assert $page) => $page->where('settings.darkTheme', ''));

        $this->put('/studio/site-settings', $this->form(['dark_theme' => 'blue-hour']))->assertSessionHasNoErrors();
        $this->assertSame('blue-hour', (new SiteSettings)->darkTheme());
        $this->assertSame('Look for dark devices: Blue Hour & Deep Pines', ActivityLogEntry::query()->latest('id')->first()->summary);

        // A save that does not speak of it leaves it.
        $this->put('/studio/site-settings', $this->form())->assertSessionHasNoErrors();
        $this->assertSame('blue-hour', (new SiteSettings)->darkTheme());
    }

    public function test_emptying_the_optional_values_clears_them(): void
    {
        app(SiteSettings::class)->setMany(['home_headline' => 'Mine', 'home_text' => 'Words', 'contact_email' => 'a@example.com']);

        $this->put('/studio/site-settings', $this->form())->assertRedirect();

        $settings = new SiteSettings;
        $this->assertNull($settings->homeHeadline());
        $this->assertSame('', $settings->homeText());
        $this->assertNull($settings->contactEmail());
    }

    public function test_bad_values_are_refused_in_plain_words_and_nothing_is_stored_or_logged(): void
    {
        $cases = [
            'theme' => ['theme', 'no-such-theme', 'Choose one of the looks.'],
            'no theme' => ['theme', '', 'Choose one of the looks.'],
            'a light look for dark devices' => ['dark_theme', 'rose-dawn', 'Choose one of the dark looks, or the same look for everyone.'],
            'long headline' => ['home_headline', str_repeat('x', 101), 'The headline can be up to 100 characters.'],
            'long text' => ['home_text', str_repeat('x', 601), 'The words under the headline can be up to 600 characters.'],
            'not an email' => ['contact_email', 'not-an-email', 'That doesn’t look like an email address. It should look like name@example.com.'],
            'long email' => ['contact_email', str_repeat('a', 250).'@example.com', 'That email address is too long.'],
        ];

        foreach ($cases as $label => [$field, $value, $message]) {
            $this->from('/studio/site-settings')
                ->put('/studio/site-settings', $this->form([$field => $value]))
                ->assertRedirect('/studio/site-settings')
                ->assertSessionHasErrors([$field => $message]);

            $this->assertSame(0, Setting::query()->count(), "{$label} stored something");
            $this->assertSame(0, ActivityLogEntry::query()->count(), "{$label} was logged");
        }
    }

    public function test_the_limits_count_characters_not_bytes(): void
    {
        $this->put('/studio/site-settings', $this->form(['home_headline' => str_repeat('é', 100)]))
            ->assertSessionHasNoErrors();

        $this->assertSame(str_repeat('é', 100), (new SiteSettings)->homeHeadline());
    }

    public function test_a_list_where_text_belongs_is_refused_not_a_server_error(): void
    {
        $this->put('/studio/site-settings', $this->form(['home_headline' => ['a'], 'theme' => ['morning-mist']]))
            ->assertSessionHasErrors(['home_headline', 'theme']);
    }

    public function test_each_change_is_logged_by_name_without_the_words_or_the_address(): void
    {
        $this->put('/studio/site-settings', $this->form([
            'theme' => 'blue-hour',
            'home_headline' => 'A secret headline',
            'home_text' => 'Secret paragraph',
            'contact_email' => 'private@example.com',
        ]));

        $entry = ActivityLogEntry::query()->sole();
        $this->assertSame(ActivityAction::SettingsChanged, $entry->action);
        $this->assertTrue($entry->user->is($this->admin));
        $this->assertNull($entry->subject_type);
        $this->assertSame(
            'Theme: Morning Mist & Spruce to Blue Hour & Deep Pines; Home headline changed; Home text changed; Contact email changed',
            $entry->summary,
        );
        $this->assertStringNotContainsString('secret', strtolower($entry->summary));
        $this->assertStringNotContainsString('private@', $entry->summary);
        $this->assertLessThanOrEqual(160, mb_strlen($entry->summary));
    }

    public function test_only_what_changed_is_named_and_an_unchanged_save_logs_nothing(): void
    {
        $this->put('/studio/site-settings', $this->form(['contact_email' => 'a@example.com']));
        $this->assertSame('Contact email changed', ActivityLogEntry::query()->latest('id')->first()->summary);

        $before = ActivityLogEntry::query()->count();
        $this->put('/studio/site-settings', $this->form(['contact_email' => ' a@example.com ']))->assertSessionHasNoErrors();
        $this->assertSame($before, ActivityLogEntry::query()->count(), 'a save that changes nothing is not a change');

        $this->put('/studio/site-settings', $this->form(['contact_email' => 'a@example.com', 'theme' => 'birch-shore']));
        $this->assertSame(
            'Theme: Morning Mist & Spruce to Birch Shore & Quiet Water',
            ActivityLogEntry::query()->latest('id')->first()->summary,
        );
    }

    public function test_a_save_stores_all_four_values_or_none(): void
    {
        $this->put('/studio/site-settings', $this->form(['theme' => 'blue-hour', 'contact_email' => 'bad']))
            ->assertSessionHasErrors('contact_email');

        $this->assertSame('morning-mist', (new SiteSettings)->theme());
    }

    public function test_the_saved_theme_drives_the_public_pages(): void
    {
        $this->get('/styleguide/home')->assertSee('data-theme="morning-mist" data-scheme="light"', false);

        $this->put('/studio/site-settings', $this->form(['theme' => 'blue-hour']));

        $this->get('/styleguide/home')
            ->assertSee('data-theme="blue-hour" data-scheme="dark"', false)
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'blue-hour'));
        $this->get('/styleguide')->assertSee('data-theme="blue-hour"', false);
    }

    public function test_the_studio_keeps_its_neutral_palette_whatever_the_theme(): void
    {
        $this->put('/studio/site-settings', $this->form(['theme' => 'blue-hour']));

        $this->get('/studio/site-settings')->assertDontSee('data-theme=', false);
    }

    public function test_the_query_string_still_previews_another_theme_outside_production_without_saving_it(): void
    {
        $this->put('/studio/site-settings', $this->form(['theme' => 'blue-hour']));

        $this->get('/styleguide/home?theme=birch-shore')->assertSee('data-theme="birch-shore"', false);
        $this->assertSame('blue-hour', (new SiteSettings)->theme());
    }

    public function test_in_production_the_query_string_cannot_override_the_saved_theme(): void
    {
        $this->put('/studio/site-settings', $this->form(['theme' => 'blue-hour']));

        $this->app->detectEnvironment(fn () => 'production');

        $this->get('/?theme=birch-shore')
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'blue-hour'));
        // And the sample pages that would show it are not served at all.
        $this->get('/styleguide/home?theme=birch-shore')->assertNotFound();
    }

    public function test_a_stale_saved_theme_does_not_break_the_screen_or_the_site(): void
    {
        DB::table('settings')->insert(['key' => 'theme', 'value' => '"retired-theme"']);

        $this->get('/studio/site-settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('settings.theme', 'morning-mist'));
        $this->get('/styleguide/home')->assertOk()->assertSee('data-theme="morning-mist"', false);
    }

    public function test_an_editor_can_neither_see_nor_change_the_settings(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        $this->get('/studio/site-settings')->assertForbidden();
        $this->put('/studio/site-settings', $this->form(['theme' => 'blue-hour']))->assertForbidden();

        $this->assertSame(0, Setting::query()->count());
        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    public function test_the_settings_are_not_in_the_page_for_people_without_the_permission(): void
    {
        app(SiteSettings::class)->set('contact_email', 'private@example.com');

        $this->actingAs(User::factory()->editor()->create());

        $this->get('/studio')->assertDontSee('private@example.com');
    }
}
