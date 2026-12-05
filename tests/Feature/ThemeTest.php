<?php

namespace Tests\Feature;

use App\Support\Theme;
use App\Support\Themes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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
            ->where('theme.slug', 'misty-lake')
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
                'slug' => 'misty-lake',
                'name' => 'Misty lake at first light',
                'scheme' => 'light',
                'assetBase' => asset('themes/misty-lake'),
            ])
        );
    }

    public function test_active_theme_comes_from_config()
    {
        config(['site.default_theme' => 'winter-birches']);

        $this->get(route('styleguide'))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'winter-birches'));
    }

    public function test_query_string_previews_a_theme_outside_production()
    {
        $this->get(route('styleguide', ['theme' => 'alpine-dusk']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('theme.slug', 'alpine-dusk')
                ->where('theme.scheme', 'dark')
                ->where('theme.assetBase', asset('themes/alpine-dusk'))
            );

        $this->get(route('login', ['theme' => 'winter-birches']))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'winter-birches'));
    }

    public function test_query_string_is_ignored_in_production()
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get(route('login', ['theme' => 'alpine-dusk']))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'misty-lake'));
    }

    public function test_unknown_theme_falls_back_to_the_default()
    {
        $this->get(route('styleguide', ['theme' => 'no-such-theme']))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'misty-lake'));

        $this->get(route('styleguide', ['theme' => ['alpine-dusk']]))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'misty-lake'));
    }

    public function test_unknown_configured_theme_falls_back_to_the_first_registered()
    {
        config(['site.default_theme' => 'retired-theme']);

        $this->assertSame(array_key_first(config('site.themes')), app(Themes::class)->active()->slug);
    }

    public function test_themed_pages_render_the_theme_on_the_root_element()
    {
        $response = $this->get(route('styleguide', ['theme' => 'alpine-dusk']));

        $response->assertSee('data-theme="alpine-dusk" data-scheme="dark"', false);
        $this->assertMatchesRegularExpression($this->themeStylesheetPattern('alpine-dusk'), (string) $response->getContent());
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
        $otherTheme = $this->get(route('styleguide', ['theme' => 'alpine-dusk']))->viewData('page')['version'];

        $this->assertNotSame($studio, $site);
        $this->assertNotSame($site, $otherTheme);

        $this->get(route('styleguide'), ['X-Inertia' => 'true', 'X-Inertia-Version' => $studio])
            ->assertStatus(409);
    }

    public function test_every_registered_theme_has_its_stylesheet_and_scenery()
    {
        foreach (app(Themes::class)->all() as $theme) {
            $this->assertFileExists(base_path($theme->stylesheet()));
            $this->assertStringContainsString("[data-theme='{$theme->slug}']", (string) file_get_contents(base_path($theme->stylesheet())));

            foreach (['hero.svg', 'shore.svg', 'cairn.svg'] as $file) {
                $this->assertFileExists(public_path("themes/{$theme->slug}/{$file}"));
            }
        }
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

        $this->assertSame('alpine-dusk', $themes->forRequest(Request::create('/', 'GET', ['theme' => 'alpine-dusk']))->slug);
        $this->assertSame('misty-lake', $themes->forRequest(Request::create('/', 'GET', ['theme' => '../etc']))->slug);
    }
}
