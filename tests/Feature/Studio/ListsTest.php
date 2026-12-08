<?php

namespace Tests\Feature\Studio;

use App\Models\Artwork;
use App\Models\Page;
use App\Models\User;
use Database\Seeders\PageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Artwork and Pages lists: real data, in the right order, with the
 * status words Cornelia sees.
 */
class ListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_artwork_list_shows_every_piece_but_the_trashed_in_the_default_order(): void
    {
        $curatedSecond = Artwork::factory()->curatedAt(2)->published()->create(['title' => 'Curated second']);
        $curatedFirst = Artwork::factory()->curatedAt(1)->create(['title' => 'Curated first']);
        $published = Artwork::factory()->published(now()->subDay())->create(['title' => 'Published yesterday']);
        $hidden = Artwork::factory()->archived(now()->subDays(5))->create(['title' => 'Hidden']);
        $untitled = Artwork::factory()->create(['title' => '']);
        Artwork::factory()->trashed()->create(['title' => 'Trashed']);

        $expected = Artwork::query()->inDefaultOrder()->pluck('id')->all();
        $this->assertCount(5, $expected);

        $this->actingAs(User::factory()->editor()->create())
            ->get('/studio/artwork')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/artwork/index')
                ->has('pieces', 5)
                ->where('pieces.0.id', $curatedFirst->id)
                ->where('pieces.1.id', $curatedSecond->id)
                ->where('pieces.1.statusLabel', 'On the site')
                ->where('pieces', fn ($pieces) => collect($pieces)->pluck('id')->all() === $expected)
                ->where('pieces', fn ($pieces) => collect($pieces)->firstWhere('id', $hidden->id)['statusLabel'] === 'Hidden')
                ->where('pieces', fn ($pieces) => collect($pieces)->firstWhere('id', $untitled->id)['title'] === 'Untitled piece')
                ->where('pieces', fn ($pieces) => collect($pieces)->firstWhere('id', $published->id)['status'] === 'published'),
            );
    }

    public function test_the_artwork_list_is_empty_when_there_are_no_pieces(): void
    {
        $this->actingAs(User::factory()->editor()->create())
            ->get('/studio/artwork')
            ->assertInertia(fn (Assert $page) => $page->where('pieces', []));
    }

    public function test_the_pages_list_shows_the_site_pages_first_with_their_status(): void
    {
        $this->seed(PageSeeder::class);
        Page::factory()->create(['title' => 'Workshops'])->publish();
        Page::factory()->create(['title' => 'Classes']);
        Page::factory()->create(['title' => 'Gone'])->delete();

        $this->actingAs(User::factory()->editor()->create())
            ->get('/studio/pages')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/pages/index')
                ->has('pages', 5)
                ->where('pages.0.title', 'About')
                ->where('pages.0.statusLabel', 'Draft')
                ->where('pages.1.title', 'Commissions')
                ->where('pages.1.isSystem', true)
                ->where('pages.2.title', 'Contact')
                ->where('pages.3.title', 'Classes')
                ->where('pages.4.title', 'Workshops')
                ->where('pages.4.status', 'published')
                ->where('pages.4.statusLabel', 'On the site'),
            );
    }
}
