<?php

namespace Tests\Feature\Testing;

use App\Models\ActivityLogEntry;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The browser tests' fixture routes (App\Testing\BrowserFixturesController)
 * exist only in the isolated browser-testing instance, never here, in
 * development or in production.
 */
class BrowserFixtureRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_fixture_routes_do_not_exist_outside_the_browser_testing_instance(): void
    {
        $fixtureRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'e2e'));

        $this->assertCount(0, $fixtureRoutes);

        $page = Page::factory()->create();

        $this->postJson('/e2e/fixtures/pages', ['title' => 'X'])->assertNotFound();
        $this->getJson("/e2e/fixtures/pages/{$page->id}")->assertNotFound();
        $this->patchJson("/e2e/fixtures/pages/{$page->id}", ['title' => 'X'])->assertNotFound();
        $this->postJson('/e2e/fixtures/artwork', ['title' => 'X'])->assertNotFound();
        $this->getJson('/e2e/fixtures/artwork/1')->assertNotFound();
        $this->deleteJson('/e2e/fixtures/settings')->assertNotFound();
        $this->postJson('/e2e/fixtures/shop/series', ['title' => 'X'])->assertNotFound();
        $this->patchJson('/e2e/fixtures/shop/series/1', ['price' => 1])->assertNotFound();
        $this->postJson('/e2e/fixtures/activity', ['count' => 3])->assertNotFound();
        $this->assertSame(0, ActivityLogEntry::query()->count());
        $this->postJson('/e2e/fixtures/people')->assertNotFound();
        $this->get('/e2e/fixtures/session/hold?ms=10')->assertNotFound();
    }

    public function test_no_session_can_be_copied_outside_the_browser_testing_instance(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/e2e/fixtures/session/copy')
            ->assertNotFound();
    }
}
