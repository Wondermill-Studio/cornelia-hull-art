<?php

namespace Tests\Feature\Catalog;

use App\Models\Page;
use App\Pages\SystemPages;
use Database\Seeders\PageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * Pages added in code that show her words (docs/adding-pages.md): made
 * once, by a fixed key, and never touched again, however often the
 * provisioning runs.
 */
class SystemPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_makes_each_page_once_as_an_empty_draft_marked_as_part_of_the_site(): void
    {
        $this->assertSame(['about', 'contact', 'commissions'], SystemPages::provision());

        foreach (SystemPages::PAGES as $key => $title) {
            $page = Page::query()->where('slug', $key)->sole();

            $this->assertSame([$title, true, 'draft', null, null], [$page->title, $page->is_system, $page->status->value, $page->body, $page->published_at]);
        }

        $this->assertSame([], SystemPages::provision(), 'a second run makes nothing');
        $this->assertSame(3, Page::withTrashed()->count());
    }

    public function test_running_it_again_over_her_edited_published_and_trashed_pages_changes_nothing(): void
    {
        // A page added in code, at an address the application keeps for itself.
        $pages = [...SystemPages::PAGES, 'quote' => 'Asking for a quote'];
        $this->assertSame(['about', 'contact', 'commissions', 'quote'], SystemPages::provision($pages));

        // She retitles and writes one and puts it on the site; edits another
        // and leaves it a draft; and the third is in the trash.
        $about = Page::query()->where('slug', 'about')->sole();
        $about->forceFill(['title' => 'About me and the stones', 'intro' => 'Hello.', 'body' => '<p>My own words.</p>', 'meta_description' => 'Mine'])->save();
        $about->publish();
        $quote = Page::query()->where('slug', 'quote')->sole();
        $quote->forceFill(['body' => '<p>Half written.</p>'])->save();
        Page::query()->where('slug', 'contact')->toBase()->update(['deleted_at' => now(), 'title' => 'Write to me']);

        $before = Page::withTrashed()->orderBy('id')->get()->map->getAttributes()->all();

        // A deploy, twice; and the seeder itself, as `db:seed --force` runs it.
        $this->assertSame([], SystemPages::provision($pages));
        $this->assertSame([], SystemPages::provision($pages));
        $this->seed(PageSeeder::class);
        $this->seed(PageSeeder::class);

        $this->assertSame($before, Page::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(), 'not a column of any page changed');
        $this->assertSame(4, Page::withTrashed()->count(), 'and none was made again, not even for the one in the trash');
        $this->assertSame('<p>My own words.</p>', Page::query()->where('slug', 'about')->value('body'));
    }

    public function test_a_page_added_in_code_needs_its_address_reserved_first(): void
    {
        $this->expectException(LogicException::class);

        try {
            SystemPages::provision(['workshops' => 'Workshops']);
        } finally {
            $this->assertSame(0, Page::query()->where('slug', 'workshops')->count());
        }
    }

    public function test_a_page_at_a_reserved_address_is_served_only_by_the_route_that_asks_for_it(): void
    {
        SystemPages::provision(['quote' => 'Asking for a quote']);
        $page = Page::query()->where('slug', 'quote')->sole();
        $page->forceFill(['body' => '<p>QUOTEWORDSMARKER</p>'])->save();
        $page->publish();

        // No route asks for it yet, so it is nowhere: not at its key, in no menu, in no sitemap.
        $this->get('/quote')->assertNotFound()->assertDontSee('QUOTEWORDSMARKER');
        $home = $this->get('/')->viewData('page')['props']['site'];
        $this->assertNotContains('Asking for a quote', array_column([...$home['nav'], ...$home['footer']], 'label'));
        $this->assertStringNotContainsString('/quote', $this->get('/sitemap.xml')->streamedContent());
    }
}
