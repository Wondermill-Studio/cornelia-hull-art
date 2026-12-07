<?php

namespace Tests\Feature\Catalog;

use App\Models\Artwork;
use App\Models\Page;
use App\Support\ReservedPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A page is served at `/{slug}`, so its address must never be one of the
 * site's own (App\Support\ReservedPaths).
 */
class ReservedPathsTest extends TestCase
{
    use RefreshDatabase;

    /** Her own page's address: served as a page, never reserved. */
    private const PAGE_ADDRESSES = ['about'];

    public function test_the_first_part_of_every_address_the_site_answers_is_reserved(): void
    {
        $missing = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route): bool => in_array('GET', $route->methods(), true))
            ->map(fn (RouteDefinition $route): string => Str::before(ltrim($route->uri(), '/'), '/'))
            // The home page, and an address that is itself a parameter ({page}).
            ->reject(fn (string $first): bool => $first === '' || str_starts_with($first, '{'))
            ->reject(fn (string $first): bool => in_array($first, self::PAGE_ADDRESSES, true))
            ->unique()
            ->reject(fn (string $first): bool => ReservedPaths::contains($first))
            ->values()
            ->all();

        $this->assertSame([], $missing, 'Add these to App\Support\ReservedPaths::LIST.');
    }

    public function test_the_named_addresses_are_reserved_and_her_pages_are_not(): void
    {
        foreach (['studio', 'login', 'logout', 'register', 'forgot-password', 'reset-password', 'two-factor-challenge', 'user', 'email', 'invitation', 'set-up', 'link', 'uploads', 'storage', 'up', 'styleguide', 'gallery', 'artwork', 'e2e', 'build', 'api', 'assets', 'favicon.ico', 'robots.txt', 'sitemap.xml', 'contact'] as $path) {
            $this->assertTrue(ReservedPaths::contains($path), $path);
        }

        $this->assertTrue(ReservedPaths::contains('Studio'));
        $this->assertTrue(ReservedPaths::contains('/login/'));
        $this->assertFalse(ReservedPaths::contains('about'));
        $this->assertFalse(ReservedPaths::contains('studio-2'));
        $this->assertFalse(ReservedPaths::contains('my-studio'));
    }

    public function test_the_public_site_serves_a_page_only_from_an_address_that_could_be_one(): void
    {
        foreach (['about', 'contact-2', 'studio-2', 'my-studio', 'workshops-2027'] as $path) {
            $this->assertTrue(ReservedPaths::couldBePage($path), $path);
        }

        // Reserved, files and folders the web server serves, and addresses
        // not in the form a page's address takes.
        foreach (['studio', 'gallery', 'artwork', 'contact', 'storage', 'themes', 'placeholders', 'fonts', 'favicon.svg', 'index.php', 'About', 'about/more', '-about', 'about-', 'a--b', ''] as $path) {
            $this->assertFalse(ReservedPaths::couldBePage($path), $path);
        }
    }

    public function test_a_page_titled_like_a_site_address_gets_a_numbered_address(): void
    {
        $this->assertSame('studio-2', Page::create(['title' => 'Studio'])->publish()->slug);
        $this->assertSame('studio-3', Page::create(['title' => 'STUDIO'])->publish()->slug);
        $this->assertSame('login-2', Page::create(['title' => 'Login'])->publish()->slug);
        $this->assertSame('gallery-2', Page::create(['title' => 'Gallery'])->publish()->slug);
        $this->assertSame('up-2', Page::create(['title' => 'Up'])->publish()->slug);
        $this->assertSame('my-studio', Page::create(['title' => 'My studio'])->publish()->slug);
        // The Contact page with the form is the system page; no other page takes its address.
        $this->assertSame('contact-2', Page::create(['title' => 'Contact'])->publish()->slug);
    }

    public function test_pieces_live_in_their_own_folder_and_may_take_these_words(): void
    {
        $this->assertSame('studio', Artwork::uniqueSlugFor('Studio'));
    }
}
