<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The featured-panel comparison (the design audit's AU-42, `D-240`) is an
 * experiment for the owner's eye: a development page, never a page of the
 * site.
 */
class StyleguideFeaturedComparisonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_comparison_renders_outside_production(): void
    {
        $response = $this->get(route('styleguide.featured-comparison'));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('site/styleguide-featured')
            ->where('theme.slug', 'morning-mist')
        );
        $this->assertFileExists(public_path('placeholders/painting-panorama.svg'));
    }

    public function test_the_comparison_is_not_found_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get(route('styleguide.featured-comparison'))->assertNotFound();
        $this->get('/styleguide/featured-comparison?set=mixed&show=b')->assertNotFound();
    }

    public function test_the_comparison_wears_the_look_asked_for(): void
    {
        $this->assertContains('themed', app('router')->getRoutes()->getByName('styleguide.featured-comparison')?->gatherMiddleware() ?? []);

        $this->get(route('styleguide.featured-comparison', ['theme' => 'blue-hour']))
            ->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'blue-hour'));
    }
}
