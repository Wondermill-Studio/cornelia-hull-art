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
            ->where('theme.slug', 'morning-mist')
            ->where('theme.assetBase', asset('themes/morning-mist'))
            ->has('themes', count(config('site.themes')))
            ->has('themes.0', fn (Assert $theme) => $theme
                ->hasAll(['slug', 'name', 'scheme', 'description', 'typefaces'])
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
        $response = $this->get(route('styleguide.home', ['theme' => 'blue-hour']));

        $response->assertInertia(fn (Assert $page) => $page
            ->where('theme.slug', 'blue-hour')
            ->where('theme.scheme', 'dark')
            ->where('theme.assetBase', asset('themes/blue-hour'))
        );
        $response->assertSee('data-theme="blue-hour" data-scheme="dark"', false);
        $this->assertMatchesRegularExpression($this->themeStylesheetPattern('blue-hour'), (string) $response->getContent());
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
