<?php

namespace Tests\Feature\Catalog;

use App\Enums\SettingKey;
use App\Models\Setting;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class SiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_unset_keys_read_as_their_defaults(): void
    {
        $settings = new SiteSettings;

        $this->assertSame(config('site.default_theme'), $settings->theme());
        $this->assertSame('Stillness, painted on stone', $settings->homeHeadline());
        $this->assertSame('', $settings->homeText());
        $this->assertNull($settings->contactEmail());
    }

    public function test_values_are_stored_as_json_and_read_back(): void
    {
        $settings = new SiteSettings;

        $settings->set('theme', 'alpine-dusk');
        $settings->set(SettingKey::HomeHeadline, '  Quiet things  ');
        $settings->set('contact_email', 'cornelia@example.com');
        $settings->set('home_text', "Line one\nLine two");

        $fresh = new SiteSettings;
        $this->assertSame('alpine-dusk', $fresh->theme());
        $this->assertSame('Quiet things', $fresh->homeHeadline());
        $this->assertSame('cornelia@example.com', $fresh->contactEmail());
        $this->assertSame("Line one\nLine two", $fresh->homeText());
        $this->assertSame('"alpine-dusk"', DB::table('settings')->where('key', 'theme')->value('value'));
    }

    public function test_setting_a_value_again_replaces_it(): void
    {
        $settings = new SiteSettings;
        $settings->set('theme', 'alpine-dusk');
        $settings->set('theme', 'winter-birches');

        $this->assertSame('winter-birches', $settings->theme());
        $this->assertSame(1, Setting::query()->count());
    }

    public function test_the_contact_email_can_be_cleared(): void
    {
        $settings = new SiteSettings;
        $settings->set('contact_email', 'a@example.com');
        $settings->set('contact_email', null);
        $this->assertNull($settings->contactEmail());

        $settings->set('contact_email', 'a@example.com');
        $settings->set('contact_email', '   ');
        $this->assertNull($settings->contactEmail());
    }

    public function test_unknown_keys_are_rejected_for_reading_and_writing(): void
    {
        $settings = new SiteSettings;

        foreach ([fn () => $settings->get('shipping_flat_cents'), fn () => $settings->set('shop_enabled', '1'), fn () => $settings->setMany(['theme' => 'x', 'nope' => 'y'])] as $attempt) {
            try {
                $attempt();
                $this->fail('An unknown key was accepted.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Unknown setting', $e->getMessage());
            }
        }

        $this->assertSame(0, Setting::query()->count(), 'a rejected batch writes nothing');
    }

    public function test_bad_values_are_rejected_and_nothing_is_written(): void
    {
        $settings = new SiteSettings;

        $bad = [
            ['theme', ''],
            ['theme', null],
            ['theme', ['a']],
            ['theme', 12],
            ['home_headline', str_repeat('x', 201)],
            ['home_text', str_repeat('x', 2001)],
            ['contact_email', 'not-an-email'],
        ];

        foreach ($bad as [$key, $value]) {
            try {
                $settings->set($key, $value);
                $this->fail("{$key} accepted a bad value.");
            } catch (InvalidArgumentException) {
                // expected
            }
        }

        $this->assertSame(0, Setting::query()->count());
    }

    public function test_reads_are_cached_within_the_instance_and_refreshed_by_its_own_writes(): void
    {
        $settings = new SiteSettings;
        $settings->set('theme', 'alpine-dusk');

        DB::enableQueryLog();
        $settings->theme();
        $settings->homeHeadline();
        $settings->contactEmail();
        $this->assertCount(1, DB::getQueryLog(), 'one read of the table serves every key');

        DB::table('settings')->where('key', 'theme')->update(['value' => '"winter-birches"']);
        $this->assertSame('alpine-dusk', $settings->theme(), 'a write made elsewhere is not seen mid-request');

        $settings->flush();
        $this->assertSame('winter-birches', $settings->theme());

        $settings->set('theme', 'misty-lake');
        $this->assertSame('misty-lake', $settings->theme());
    }

    public function test_the_container_shares_one_instance_per_request(): void
    {
        $this->assertSame(app(SiteSettings::class), app(SiteSettings::class));
    }

    public function test_junk_rows_in_the_table_are_ignored(): void
    {
        DB::table('settings')->insert([
            ['key' => 'theme', 'value' => '["not","a","string"]'],
            ['key' => 'legacy_thing', 'value' => '"x"'],
        ]);

        $this->assertSame(config('site.default_theme'), (new SiteSettings)->theme());
    }
}
