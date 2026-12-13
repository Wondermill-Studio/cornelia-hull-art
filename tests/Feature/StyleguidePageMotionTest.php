<?php

namespace Tests\Feature;

use App\Site\SearchEngines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The sample pages for the browser tests of page transitions
 * (docs/motion.md). Like the rest of the styleguide, not in production.
 */
class StyleguidePageMotionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function samples(): array
    {
        return [
            'forgetful' => ['/styleguide/page-motion/forgetful'],
            'own' => ['/styleguide/page-motion/own'],
            'a step' => ['/styleguide/page-motion/steps/2'],
        ];
    }

    #[DataProvider('samples')]
    public function test_a_sample_is_a_public_page_outside_production(string $path)
    {
        $this->get($path)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('site/styleguide-page-motion')
                ->has('sample.label')
                ->has('site.nav')
                ->where('meta.robots', SearchEngines::NOINDEX)
            );
    }

    #[DataProvider('samples')]
    public function test_a_sample_is_not_found_in_production(string $path)
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get($path)->assertNotFound();
    }

    public function test_the_steps_lead_from_one_to_the_next_and_end()
    {
        $this->get('/styleguide/page-motion/steps/1')->assertInertia(fn (Assert $page) => $page
            ->where('sample.case', 'steps')
            ->where('sample.step', 1)
            ->where('sample.nextHref', '/styleguide/page-motion/steps/2')
        );
        $this->get('/styleguide/page-motion/steps/3')->assertInertia(fn (Assert $page) => $page
            ->where('sample.nextHref', null)
        );
    }

    public function test_nothing_else_is_served_under_the_samples_address()
    {
        $this->get('/styleguide/page-motion/steps/4')->assertNotFound();
        $this->get('/styleguide/page-motion/steps')->assertNotFound();
        $this->get('/styleguide/page-motion/other')->assertNotFound();
    }
}
