<?php

namespace Tests\Feature\Catalog;

use App\Models\Artwork;
use App\Models\Category;
use App\Models\Page;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_the_collections_subjects_and_system_pages(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(
            [['Stones', 'Stone', 'stones', 1], ['Painted objects', 'Painted object', 'painted-objects', 2], ['Paintings and drawings', 'Painting or drawing', 'paintings-and-drawings', 3]],
            Category::query()->inOrder()->get()->map(fn (Category $c) => [$c->name, $c->singular, $c->slug, $c->sort_order])->all(),
        );
        $this->assertSame(
            [['Landscapes', 'landscapes'], ['Wildlife', 'wildlife'], ['Animals and Pets', 'animals-and-pets'], ['Whimsy', 'whimsy'], ['Florals', 'florals'], ['People', 'people']],
            Subject::query()->inOrder()->get()->map(fn (Subject $s) => [$s->name, $s->slug])->all(),
        );

        $pages = Page::query()->orderBy('id')->get();
        $this->assertSame(['about', 'contact', 'commissions'], $pages->pluck('slug')->all());
        $this->assertSame(['About', 'Contact', 'Commissions'], $pages->pluck('title')->all());
        $this->assertTrue($pages->every(fn (Page $p) => $p->is_system));
    }

    public function test_it_creates_no_people_and_no_artworks(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, Artwork::withTrashed()->count());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->seed(DatabaseSeeder::class);
        $before = [Category::query()->get()->toArray(), Subject::query()->get()->toArray(), Page::query()->get()->toArray()];

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame($before, [Category::query()->get()->toArray(), Subject::query()->get()->toArray(), Page::query()->get()->toArray()]);
        $this->assertSame([3, 6, 3], [Category::count(), Subject::count(), Page::count()]);
    }

    public function test_running_it_again_does_not_overwrite_her_work(): void
    {
        $this->seed(DatabaseSeeder::class);

        $about = Page::query()->where('slug', 'about')->firstOrFail();
        $about->forceFill(['body' => '<p>My story</p>'])->save();
        $about->publish();

        $wildlife = Subject::query()->where('slug', 'wildlife')->firstOrFail();
        $wildlife->update(['name' => 'Wild things']);

        $whimsy = Subject::query()->where('slug', 'whimsy')->firstOrFail();
        $whimsy->delete();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame('<p>My story</p>', Page::query()->where('slug', 'about')->value('body'));
        $this->assertSame('Wild things', Subject::query()->where('slug', 'wildlife')->value('name'));
        $this->assertSame(1, Subject::onlyTrashed()->count(), 'a trashed subject is not brought back or duplicated');
        $this->assertSame(5, Subject::query()->count());
    }

    public function test_running_it_again_leaves_the_collections_as_she_arranged_them(): void
    {
        $this->seed(DatabaseSeeder::class);
        Category::query()->where('slug', 'stones')->update(['name' => 'Rocks', 'sort_order' => 9]);
        Category::query()->where('slug', 'painted-objects')->firstOrFail()->delete();

        $this->seed(DatabaseSeeder::class);

        $stones = Category::query()->where('slug', 'stones')->firstOrFail();
        $this->assertSame(['Rocks', 9], [$stones->name, $stones->sort_order]);
        $this->assertSame(1, Category::onlyTrashed()->count(), 'a removed collection is not brought back or duplicated');
        $this->assertSame(2, Category::query()->count());
    }
}
