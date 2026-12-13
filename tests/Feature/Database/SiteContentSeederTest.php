<?php

namespace Tests\Feature\Database;

use App\Enums\PageStatus;
use App\Enums\SettingKey;
use App\Models\Page;
use App\Saving\PageForm;
use App\Shop\PolicyPages;
use App\Support\RichText;
use App\Support\SiteSettings;
use Database\Seeders\PageSeeder;
use Database\Seeders\SiteContentReplaceSeeder;
use Database\Seeders\SiteContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * The site's starting words (D-292): filled in where nothing is written,
 * never over words that are there, within the limits the studio keeps.
 */
class SiteContentSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_empty_site_gets_its_home_words_its_pages_and_its_policies_all_on_the_site(): void
    {
        $this->seed(SiteContentSeeder::class);

        $settings = app(SiteSettings::class);
        $this->assertSame(SiteContentSeeder::home()['headline'], $settings->homeHeadline());
        $this->assertSame(SiteContentSeeder::home()['text'], $settings->homeText());

        foreach (array_keys(SiteContentSeeder::systemPages()) as $slug) {
            $page = Page::query()->where('slug', $slug)->sole();
            $this->assertSame(PageStatus::Published, $page->status, $slug);
            $this->assertNotSame('', trim(strip_tags((string) $page->body)), $slug);
        }

        $onSite = app(PolicyPages::class)->onSite();
        $this->assertSame(['shipping', 'returns', 'privacy'], array_keys($onSite));

        foreach ($onSite as $kind => $page) {
            $this->assertSame($kind, $page->slug);
        }

        $this->get('/about')->assertOk()->assertSee('Painting on stone');
        $this->get('/contact')->assertOk()->assertSee('I read every message myself');
        $this->get('/shipping')->assertOk()->assertSee('within the United States');
        $this->get('/returns')->assertOk();
        $this->get('/privacy')->assertOk()->assertSee('handled by Stripe');
    }

    public function test_words_already_written_are_never_changed_and_running_it_again_changes_nothing(): void
    {
        $settings = app(SiteSettings::class);
        $settings->set(SettingKey::HomeHeadline, 'Her own headline');

        $this->seed(PageSeeder::class);
        $about = Page::query()->where('slug', 'about')->sole();
        $about->title = 'Artist Bio';
        $about->body = '<p>Her own words.</p>';
        $about->save();

        $privacy = (new Page)->forceFill(['title' => 'My privacy page', 'body' => '<p>Mine.</p>']);
        $privacy->save();
        $privacy->publish();
        $settings->set(SettingKey::PrivacyPolicyPage, $privacy->getKey());

        $this->seed(SiteContentSeeder::class);
        $pages = Page::withTrashed()->count();
        $versions = Page::withTrashed()->pluck('lock_version', 'id')->all();
        $this->seed(SiteContentSeeder::class);

        $this->assertSame('Her own headline', $settings->homeHeadline());
        $this->assertSame(SiteContentSeeder::home()['text'], $settings->homeText(), 'The empty welcome is filled.');

        $about->refresh();
        $this->assertSame('Artist Bio', $about->title);
        $this->assertSame('<p>Her own words.</p>', $about->body);
        $this->assertSame(PageStatus::Draft, $about->status, 'Her page stays as she left it.');

        $this->assertSame((string) $privacy->getKey(), $settings->get(SettingKey::PrivacyPolicyPage));
        $this->assertFalse(Page::query()->where('slug', 'privacy')->exists(), 'No second privacy page.');

        $this->assertSame($pages, Page::withTrashed()->count(), 'Running it again makes nothing.');
        $this->assertSame($versions, Page::withTrashed()->pluck('lock_version', 'id')->all(), 'Running it again changes nothing.');
    }

    public function test_a_policy_page_of_hers_that_is_off_the_site_is_neither_published_nor_chosen(): void
    {
        $draft = (new Page)->forceFill(['title' => 'Returns', 'slug' => 'returns', 'body' => '<p>Not ready yet.</p>']);
        $draft->save();

        $this->seed(SiteContentSeeder::class);

        $this->assertSame(PageStatus::Draft, $draft->refresh()->status);
        $this->assertSame('<p>Not ready yet.</p>', $draft->body);
        $this->assertNull(app(SiteSettings::class)->get(SettingKey::ReturnsPolicyPage));
    }

    public function test_the_replacing_seeder_writes_the_package_over_what_is_there_and_touches_nothing_else(): void
    {
        $settings = app(SiteSettings::class);
        $settings->set(SettingKey::HomeHeadline, 'An older headline');
        $settings->set(SettingKey::ContactEmail, 'studio@example.com');
        $this->seed(SiteContentSeeder::class);

        $about = Page::query()->where('slug', 'about')->sole();
        $about->intro = 'An older line.';
        $about->body = '<p>Older words.</p>';
        $about->save();
        $other = (new Page)->forceFill(['title' => 'Her own page', 'body' => '<p>Hers.</p>']);
        $other->save();
        $ids = Page::query()->orderBy('id')->pluck('id')->all();

        $this->seed(SiteContentReplaceSeeder::class);

        $this->assertSame(SiteContentSeeder::home()['headline'], $settings->homeHeadline());
        $this->assertSame('studio@example.com', $settings->get(SettingKey::ContactEmail));
        $about->refresh();
        $this->assertSame(SiteContentSeeder::systemPages()['about']['intro'], $about->intro);
        $this->assertStringContainsString('Painting on stone', (string) $about->body);
        $this->assertSame('<p>Hers.</p>', $other->refresh()->body);
        $this->assertSame($ids, Page::query()->orderBy('id')->pluck('id')->all(), 'The same pages, none made or removed.');
        $this->assertSame(['shipping', 'returns', 'privacy'], array_keys(app(PolicyPages::class)->onSite()));

        $versions = Page::withTrashed()->pluck('lock_version', 'id')->all();
        $this->seed(SiteContentReplaceSeeder::class);
        $this->assertSame($versions, Page::withTrashed()->pluck('lock_version', 'id')->all(), 'Running it again changes nothing.');
    }

    public function test_the_replacing_seeder_refuses_on_production(): void
    {
        config(['site.target' => 'production']);
        $this->seed(SiteContentSeeder::class);
        $about = Page::query()->where('slug', 'about')->sole();
        $about->body = '<p>Her words.</p>';
        $about->save();

        try {
            $this->seed(SiteContentReplaceSeeder::class);
            $this->fail('It ran on production.');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('production', $refused->getMessage());
        }

        $this->assertSame('<p>Her words.</p>', $about->refresh()->body);
    }

    public function test_every_word_fits_what_the_studio_allows_and_survives_its_cleaning_unchanged(): void
    {
        $this->assertLessThanOrEqual(SettingKey::HomeHeadline->limit(), mb_strlen(SiteContentSeeder::home()['headline']));
        $this->assertLessThanOrEqual(SettingKey::HomeText->limit(), mb_strlen(SiteContentSeeder::home()['text']));
        $this->assertSame(SiteContentSeeder::home()['text'], SettingKey::HomeText->normalize(SiteContentSeeder::home()['text']));

        foreach ([...SiteContentSeeder::systemPages(), ...SiteContentSeeder::policies()] as $key => $content) {
            $this->assertLessThanOrEqual(PageForm::TITLE_MAX, mb_strlen($content['title']), $key);
            $this->assertLessThanOrEqual(PageForm::INTRO_MAX, mb_strlen($content['intro']), $key);
            $this->assertLessThanOrEqual(PageForm::META_DESCRIPTION_MAX, mb_strlen($content['meta']), $key);
            $this->assertLessThanOrEqual(PageForm::BODY_MAX, mb_strlen(strip_tags($content['body'])), $key);
            // The cleaner writes ' as &#039; and <br> as <br />; nothing else may change.
            $same = fn (string $html): string => html_entity_decode(str_replace('<br />', '<br>', (string) preg_replace('/>\s+</', '><', trim($html))), ENT_QUOTES);
            $this->assertSame($same($content['body']), $same(RichText::clean($content['body'], pictures: false)), "{$key}: only what the editor can make");
        }
    }
}
