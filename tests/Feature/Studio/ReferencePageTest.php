<?php

namespace Tests\Feature\Studio;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReferencePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_reference_page_is_shown_to_anyone_who_may_use_the_studio(): void
    {
        $this->actingAs(User::factory()->editor()->create())
            ->get('/studio/reference')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('studio/reference'));
    }

    public function test_the_reference_page_is_not_served_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->actingAs(User::factory()->owner()->create())
            ->get('/studio/reference')
            ->assertNotFound();
    }
}
