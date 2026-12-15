<?php

namespace Tests\Feature;

use App\Support\SiteSettings;
use App\Support\Theme;
use App\Support\Themes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_styleguide_renders_outside_production()
    {
        $response = $this->get(route('styleguide'));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('site/styleguide')
            ->where('theme.slug', 'morning-mist')
            ->has('themes', count(config('site.themes')))
        );
    }

    public function test_styleguide_is_not_found_in_production()
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get(route('styleguide'))->assertNotFound();
    }

    public function test_shared_props_include_the_active_theme()
    {
        $response = $this->get(route('login'));

        $response->assertInertia(fn (Assert $page) => $page
            ->where('theme', [
                'slug' => 'morning-mist',
                'name' => 'Morning Mist & Spruce',
                'scheme' => 'light',
                'assetBase' => asset('themes/morning-mist'),
            ])
        );
    }

    public function test_active_theme_comes_from_config()
    {
        config(['site.default_theme' => 'birch-shore']);

        $this->get(route('styleguide'))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'birch-shore'));
    }

    public function test_query_string_previews_a_theme_outside_production()
    {
        $this->get(route('styleguide', ['theme' => 'blue-hour']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('theme.slug', 'blue-hour')
                ->where('theme.scheme', 'dark')
                ->where('theme.assetBase', asset('themes/blue-hour'))
            );

        $this->get(route('login', ['theme' => 'birch-shore']))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'birch-shore'));
    }

    public function test_query_string_is_ignored_in_production()
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get(route('login', ['theme' => 'blue-hour']))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'morning-mist'));
    }

    public function test_unknown_theme_falls_back_to_the_default()
    {
        $this->get(route('styleguide', ['theme' => 'no-such-theme']))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'morning-mist'));

        $this->get(route('styleguide', ['theme' => ['blue-hour']]))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'morning-mist'));
    }

    public function test_unknown_configured_theme_falls_back_to_the_first_registered()
    {
        config(['site.default_theme' => 'retired-theme']);

        $this->assertSame(array_key_first(config('site.themes')), app(Themes::class)->active()->slug);
    }

    public function test_themed_pages_render_the_theme_on_the_root_element()
    {
        $response = $this->get(route('styleguide', ['theme' => 'blue-hour']));

        $response->assertSee('data-theme="blue-hour" data-scheme="dark"', false);
        $this->assertMatchesRegularExpression($this->themeStylesheetPattern('blue-hour'), (string) $response->getContent());
    }

    public function test_studio_pages_keep_the_neutral_palette()
    {
        $response = $this->get(route('login'));

        $response->assertDontSee('data-theme=', false);
        foreach (array_keys((array) config('site.themes')) as $slug) {
            $this->assertDoesNotMatchRegularExpression($this->themeStylesheetPattern($slug), (string) $response->getContent());
        }
    }

    public function test_crossing_between_studio_and_site_forces_a_full_page_load()
    {
        $studio = $this->get(route('login'))->viewData('page')['version'];
        $site = $this->get(route('styleguide'))->viewData('page')['version'];
        $otherTheme = $this->get(route('styleguide', ['theme' => 'blue-hour']))->viewData('page')['version'];

        $this->assertNotSame($studio, $site);
        $this->assertNotSame($site, $otherTheme);

        $this->get(route('styleguide'), ['X-Inertia' => 'true', 'X-Inertia-Version' => $studio])
            ->assertStatus(409);
    }

    public function test_every_registered_theme_has_its_stylesheet_and_scenery()
    {
        $themes = app(Themes::class)->all();
        $this->assertCount(5, $themes);

        foreach ($themes as $theme) {
            $stylesheet = (string) file_get_contents(base_path($theme->stylesheet()));
            $this->assertFileExists(base_path($theme->stylesheet()));
            $this->assertStringContainsString("[data-theme='{$theme->slug}']", $stylesheet);
            $this->assertStringContainsString('--scenery-logo-shadow:', $stylesheet);

            foreach (['hero.webp', 'shore.webp'] as $file) {
                $this->assertFileExists(public_path("themes/{$theme->slug}/{$file}"));
            }
        }

        $signature = resource_path('images/cornelia-signature.webp');
        $this->assertFileExists($signature);
        $size = getimagesize($signature);
        $this->assertIsArray($size);
        $this->assertSame([1024, 465, IMAGETYPE_WEBP], [$size[0], $size[1], $size[2]]);
    }

    public function test_a_looks_description_names_no_typeface_and_the_styleguide_names_them()
    {
        foreach (app(Themes::class)->all() as $theme) {
            $this->assertNotSame('', $theme->description);

            foreach (array_keys($theme->fonts) as $family) {
                $first = explode(' ', $family)[0];
                $this->assertStringNotContainsString($first, $theme->description, "{$theme->slug}: Site settings shows this sentence");
            }
        }

        $this->assertSame('Lora and Mulish', app(Themes::class)->find('morning-mist')?->typefaces());

        $this->get(route('styleguide', ['theme' => 'birch-shore']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('themes.1.slug', 'birch-shore')
                ->where('themes.1.typefaces', 'Cormorant Garamond and Source Sans 3'));
    }

    public function test_font_definitions_split_italics_that_differ_from_upright_weights()
    {
        $theme = new Theme('t', 'T', 'light', '#fff', '', [
            'Lora' => ['normal' => [400], 'italic' => [400]],
            'Spectral' => ['normal' => [400], 'italic' => [300]],
        ]);

        $this->assertSame([
            ['family' => 'Lora', 'alias' => 'lora', 'weights' => [400], 'styles' => ['normal', 'italic'], 'preload' => true],
            ['family' => 'Spectral', 'alias' => 'spectral', 'weights' => [400], 'styles' => ['normal'], 'preload' => true],
            ['family' => 'Spectral', 'alias' => 'spectral-italic', 'weights' => [300], 'styles' => ['italic'], 'preload' => false],
        ], $theme->fontDefinitions());
        $this->assertSame(['lora', 'spectral', 'spectral-italic'], $theme->fontAliases());
    }

    public function test_theme_fonts_command_lists_every_family_once()
    {
        $this->artisan('theme:fonts')
            ->expectsOutputToContain('"family": "Cormorant Garamond"')
            ->assertSuccessful();
    }

    public function test_request_override_needs_a_registered_slug()
    {
        $themes = app(Themes::class);

        $this->assertSame('blue-hour', $themes->forRequest(Request::create('/', 'GET', ['theme' => 'blue-hour']))->slug);
        $this->assertSame('morning-mist', $themes->forRequest(Request::create('/', 'GET', ['theme' => '../etc']))->slug);
    }

    public function test_theme_fonts_merges_weights_when_multiple_themes_share_a_family()
    {
        config(['site.themes' => [
            'a' => ['name' => 'A', 'scheme' => 'light', 'background' => '#fff', 'description' => '', 'fonts' => ['Source Sans 3' => ['normal' => [400]]]],
            'b' => ['name' => 'B', 'scheme' => 'dark', 'background' => '#000', 'description' => '', 'fonts' => ['Source Sans 3' => ['normal' => [400, 600]]]],
        ]]);

        $this->artisan('theme:fonts')
            ->expectsOutputToContain('"weights": [')
            ->expectsOutputToContain('600')
            ->assertSuccessful();
    }

    public function test_retired_theme_migration_remaps_legacy_slugs_and_reverses(): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_09_100000_remap_retired_theme_setting.php');

        foreach ([
            'misty-lake' => 'morning-mist',
            'alpine-dusk' => 'blue-hour',
            'winter-birches' => 'birch-shore',
        ] as $retired => $replacement) {
            DB::table('settings')->updateOrInsert(
                ['key' => 'theme'],
                ['value' => json_encode($retired, JSON_THROW_ON_ERROR)],
            );

            $migration->up();

            $this->assertSame(
                json_encode($replacement, JSON_THROW_ON_ERROR),
                DB::table('settings')->where('key', 'theme')->value('value'),
            );

            $migration->down();

            $this->assertSame(
                json_encode($retired, JSON_THROW_ON_ERROR),
                DB::table('settings')->where('key', 'theme')->value('value'),
            );
        }

        // Non-retired themes are left untouched.
        DB::table('settings')->updateOrInsert(
            ['key' => 'theme'],
            ['value' => json_encode('rose-dawn', JSON_THROW_ON_ERROR)],
        );
        $migration->up();
        $this->assertSame(
            json_encode('rose-dawn', JSON_THROW_ON_ERROR),
            DB::table('settings')->where('key', 'theme')->value('value'),
        );
    }

    public function test_visitor_cookie_selects_theme_while_site_settings_stays_default_for_new_visitors(): void
    {
        app(SiteSettings::class)->set('theme', 'meadow-stone');

        // A new visitor with no cookie sees the Site settings default.
        $this->get('/')
            ->assertOk()
            ->assertSee('data-theme="meadow-stone" data-scheme="light"', false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('theme.slug', 'meadow-stone')
                ->has('siteThemes', 5)
                ->where('siteThemes.0.slug', 'morning-mist')
                ->has('siteThemes.0.swatch')
            );

        // A visitor with a valid site_theme cookie sees their chosen theme, even in production.
        $this->app->detectEnvironment(fn () => 'production');
        $this->withUnencryptedCookie(Themes::COOKIE, 'blue-hour')
            ->get('/')
            ->assertOk()
            ->assertSee('data-theme="blue-hour" data-scheme="dark"', false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('theme.slug', 'blue-hour')
                ->where('hero.headline', 'Where the evening light lingers')
            );

        // An invalid or retired cookie falls back safely to the Site settings default.
        $this->withUnencryptedCookie(Themes::COOKIE, '../etc')
            ->get('/')
            ->assertOk()
            ->assertSee('data-theme="meadow-stone"', false);

        // Studio pages ignore the visitor cookie and share no public picker options.
        $this->withUnencryptedCookie(Themes::COOKIE, 'blue-hour')
            ->get(route('login'))
            ->assertOk()
            ->assertDontSee('data-theme=', false)
            ->assertInertia(fn (Assert $page) => $page->where('siteThemes', []));
    }

    public function test_preview_query_overrides_visitor_cookie_outside_production(): void
    {
        $this->withUnencryptedCookie(Themes::COOKIE, 'blue-hour')
            ->get(route('home', ['theme' => 'rose-dawn']))
            ->assertOk()
            ->assertSee('data-theme="rose-dawn" data-scheme="light"', false);
    }

    public function test_theme_manifest_serves_assets_and_respects_custom_home_headline(): void
    {
        $response = $this->getJson(route('themes.manifest', ['slug' => 'blue-hour']));

        $response
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertJsonPath('slug', 'blue-hour')
            ->assertJsonPath('scheme', 'dark')
            ->assertJsonPath('headline', 'Where the evening light lingers')
            ->assertJsonPath('assetBase', asset('themes/blue-hour'))
            ->assertJsonStructure([
                'slug',
                'name',
                'scheme',
                'background',
                'assetBase',
                'headline',
                'css',
                'fonts' => [['alias', 'family', 'css']],
            ]);

        app(SiteSettings::class)->set('home_headline', 'A custom studio welcome');

        $this->getJson(route('themes.manifest', ['slug' => 'blue-hour']))
            ->assertOk()
            ->assertJsonPath('headline', 'A custom studio welcome');

        $this->getJson(route('themes.manifest', ['slug' => 'no-such-theme']))
            ->assertNotFound();
    }

    public function test_a_look_comes_with_its_colours_and_never_as_a_file_of_its_own(): void
    {
        foreach (array_keys((array) config('site.themes')) as $slug) {
            $css = (string) $this->getJson(route('themes.manifest', ['slug' => $slug]))->json('css');

            $this->assertMatchesRegularExpression('/\[data-theme=[\'"]?'.$slug.'[\'"]?\]/', $css);
            $this->assertStringContainsString('--foreground:', $css);
            $this->assertStringContainsString('--indicator:', $css);
            $this->assertMatchesRegularExpression('/color-scheme:\s*(only (light|dark)|(light|dark) only)/', $css);
            $this->assertStringNotContainsString('</style', $css);

            $html = (string) $this->get(route('home', ['theme' => $slug]))->getContent();
            $this->assertMatchesRegularExpression($this->themeStylesheetPattern($slug), $html);
            $this->assertDoesNotMatchRegularExpression('#<link[^>]+/'.$slug.'-[\w-]+\.css#', $html);
        }
    }

    public function test_a_page_says_its_one_scheme_so_that_a_browser_does_not_recolour_it(): void
    {
        $this->get(route('home', ['theme' => 'rose-dawn']))
            ->assertSee('<meta name="color-scheme" content="only light">', false);
        $this->get(route('home', ['theme' => 'blue-hour']))
            ->assertSee('<meta name="color-scheme" content="only dark">', false);
    }

    public function test_a_public_page_asks_dark_modes_that_rewrite_colours_to_leave_it_alone(): void
    {
        $lock = '<meta name="darkreader-lock">';

        $this->get(route('home'))->assertOk()->assertSee($lock, false);
        $this->get(route('home', ['theme' => 'blue-hour']))->assertSee($lock, false);
        $this->get('/no-such-page')->assertNotFound()->assertSee($lock, false);

        // The studio has no painting for its words to be lost on.
        $this->get(route('login'))->assertOk()->assertDontSee($lock, false);
    }

    public function test_a_visitor_who_has_chosen_nothing_is_given_both_looks_to_go_by_their_device(): void
    {
        $response = $this->get(route('home'));
        $html = (string) $response->getContent();

        $response
            ->assertSee('data-theme="morning-mist" data-scheme="light"', false)
            ->assertSee('window.siteThemeForDevice', false)
            ->assertSee('(prefers-color-scheme: dark)', false);
        $this->assertMatchesRegularExpression($this->themeStylesheetPattern('morning-mist'), $html);
        $this->assertMatchesRegularExpression($this->themeStylesheetPattern('blue-hour'), $html);
        $this->assertNull($response->getCookie(Themes::COOKIE, false), 'a look the device asked for is not a choice of hers');
    }

    public function test_a_choice_or_a_preview_leaves_nothing_for_the_device_to_decide(): void
    {
        foreach ([
            $this->withUnencryptedCookie(Themes::COOKIE, 'rose-dawn')->get(route('home')),
            $this->withUnencryptedCookie(Themes::COOKIE, '')->get(route('home', ['theme' => 'rose-dawn'])),
        ] as $response) {
            $response->assertDontSee('siteThemeForDevice', false);
            $this->assertDoesNotMatchRegularExpression($this->themeStylesheetPattern('blue-hour'), (string) $response->getContent());
        }
    }

    public function test_site_settings_decide_what_a_dark_device_is_shown(): void
    {
        $settings = app(SiteSettings::class);
        $this->assertSame('blue-hour', $settings->darkTheme());

        $settings->set('dark_theme', null);
        $this->get(route('home'))->assertDontSee('siteThemeForDevice', false);

        // The same look as the default, a light one and one no longer
        // registered: nothing to choose between.
        $settings->setMany(['theme' => 'blue-hour', 'dark_theme' => 'blue-hour']);
        $this->get(route('home'))->assertDontSee('siteThemeForDevice', false);

        $settings->setMany(['theme' => 'morning-mist', 'dark_theme' => 'rose-dawn']);
        $this->get(route('home'))->assertDontSee('siteThemeForDevice', false);

        $settings->set('dark_theme', 'retired-theme');
        $this->get(route('home'))->assertOk()->assertDontSee('siteThemeForDevice', false);
    }

    public function test_the_studio_is_given_no_look_by_the_device(): void
    {
        $this->get(route('login'))
            ->assertDontSee('siteThemeForDevice', false)
            ->assertDontSee('data-arrival', false);
    }

    public function test_cookie_theme_switches_share_the_public_inertia_version(): void
    {
        $morning = $this->withUnencryptedCookie(Themes::COOKIE, 'morning-mist')
            ->get(route('home'))
            ->viewData('page')['version'];
        $blue = $this->withUnencryptedCookie(Themes::COOKIE, 'blue-hour')
            ->get(route('gallery'))
            ->viewData('page')['version'];
        $studio = $this->get(route('login'))->viewData('page')['version'];

        $this->assertSame($morning, $blue);
        $this->assertNotSame($morning, $studio);
    }
}
