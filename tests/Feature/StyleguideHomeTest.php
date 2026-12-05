<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StyleguideHomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_sample_renders_outside_production()
    {
        $response = $this->get(route('styleguide.home'));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('site/styleguide-home')
            ->where('theme.slug', 'misty-lake')
            ->where('theme.assetBase', asset('themes/misty-lake'))
            ->has('themes', count(config('site.themes')))
            ->has('themes.0', fn (Assert $theme) => $theme
                ->hasAll(['slug', 'name', 'scheme', 'description'])
            )
        );
    }

    public function test_home_sample_is_not_found_in_production()
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get(route('styleguide.home'))->assertNotFound();
    }

    public function test_home_sample_previews_a_theme_from_the_query_string()
    {
        $response = $this->get(route('styleguide.home', ['theme' => 'alpine-dusk']));

        $response->assertInertia(fn (Assert $page) => $page
            ->where('theme.slug', 'alpine-dusk')
            ->where('theme.scheme', 'dark')
            ->where('theme.assetBase', asset('themes/alpine-dusk'))
        );
        $response->assertSee('data-theme="alpine-dusk" data-scheme="dark"', false);
        $this->assertMatchesRegularExpression($this->themeStylesheetPattern('alpine-dusk'), (string) $response->getContent());
    }

    public function test_home_sample_uses_the_themed_middleware()
    {
        $this->assertContains('themed', app('router')->getRoutes()->getByName('styleguide.home')?->gatherMiddleware() ?? []);
    }

    public function test_placeholder_images_exist()
    {
        $files = glob(public_path('placeholders/*.svg')) ?: [];

        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $this->assertStringStartsWith('<svg', (string) file_get_contents($file));
        }
    }
}
