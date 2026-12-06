<?php

namespace Tests\Feature\Catalog;

use App\Models\Artwork;
use App\Models\Exceptions\PermanentDeletionException;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class NoPermanentDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_artwork_cannot_be_force_deleted(): void
    {
        $artwork = Artwork::factory()->create();

        try {
            $artwork->forceDelete();
            $this->fail('forceDelete() was allowed.');
        } catch (PermanentDeletionException $e) {
            $this->assertStringContainsString('Move it to the trash', $e->getMessage());
        }

        $this->assertDatabaseHas('artworks', ['id' => $artwork->id]);
    }

    public function test_a_trashed_artwork_cannot_be_force_deleted_either_even_quietly(): void
    {
        $artwork = Artwork::factory()->trashed()->create();

        foreach (['forceDelete', 'forceDeleteQuietly'] as $method) {
            try {
                $artwork->{$method}();
                $this->fail("{$method}() was allowed.");
            } catch (PermanentDeletionException) {
                // expected
            }
        }

        $this->assertDatabaseHas('artworks', ['id' => $artwork->id]);
    }

    public function test_a_page_cannot_be_force_deleted(): void
    {
        $page = Page::factory()->create();

        $this->expectException(PermanentDeletionException::class);
        try {
            $page->forceDelete();
        } finally {
            $this->assertDatabaseHas('pages', ['id' => $page->id]);
        }
    }

    public function test_deleting_through_the_model_only_trashes(): void
    {
        $artwork = Artwork::factory()->create();
        $page = Page::factory()->create();

        $artwork->delete();
        $page->delete();
        Artwork::destroy($artwork->id);

        $this->assertSoftDeleted('artworks', ['id' => $artwork->id]);
        $this->assertSoftDeleted('pages', ['id' => $page->id]);
    }

    public function test_no_query_builder_path_deletes_a_row_for_good(): void
    {
        $artwork = Artwork::factory()->create();
        $page = Page::factory()->create();
        $attempts = [
            'forceDelete()' => fn (string $model, int $id) => $model::query()->whereKey($id)->forceDelete(),
            'withTrashed()->forceDelete()' => fn (string $model, int $id) => $model::withTrashed()->whereKey($id)->forceDelete(),
            'newModelQuery()->delete()' => fn (string $model, int $id) => (new $model)->newModelQuery()->whereKey($id)->delete(),
            'newQueryWithoutScopes()->delete()' => fn (string $model, int $id) => (new $model)->newQueryWithoutScopes()->whereKey($id)->delete(),
            'truncate()' => fn (string $model, int $id) => $model::query()->truncate(),
            'forceDestroy()' => fn (string $model, int $id) => $model::forceDestroy($id),
        ];

        foreach ([Artwork::class => $artwork->id, Page::class => $page->id] as $model => $id) {
            foreach ($attempts as $name => $attempt) {
                try {
                    $attempt($model, $id);
                    $this->fail("{$name} was allowed on ".class_basename($model).'.');
                } catch (PermanentDeletionException) {
                    // expected
                }

                $this->assertNotNull($model::withTrashed()->find($id), "{$name} deleted a ".class_basename($model).' for good.');
            }

            // delete() on a builder, the trash included, only trashes.
            $model::withTrashed()->whereKey($id)->delete();
            $this->assertNotNull($model::onlyTrashed()->find($id));
        }
    }

    public function test_a_system_page_cannot_even_be_trashed(): void
    {
        $page = Page::factory()->system('about')->create();

        $this->expectException(LogicException::class);
        try {
            $page->delete();
        } finally {
            $this->assertNotSoftDeleted('pages', ['id' => $page->id]);
        }
    }

    public function test_a_subject_is_soft_deleted_and_can_come_back(): void
    {
        $subject = Subject::factory()->create();

        $subject->delete();
        $this->assertSoftDeleted('subjects', ['id' => $subject->id]);

        $subject->restore();
        $this->assertNotSoftDeleted('subjects', ['id' => $subject->id]);
    }

    public function test_the_database_refuses_to_delete_a_listing_that_has_print_options(): void
    {
        $artwork = Artwork::factory()->create();
        PrintOption::factory()->create(['artwork_id' => $artwork->id]);

        try {
            DB::table('artworks')->where('id', $artwork->id)->delete();
            $this->fail('The database allowed the delete.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('foreign key constraint', strtolower($e->getMessage()));
        }

        $this->assertDatabaseHas('artworks', ['id' => $artwork->id]);
        $this->assertDatabaseCount('print_options', 1);
    }

    public function test_the_database_refuses_to_delete_a_listing_that_has_subjects(): void
    {
        $artwork = Artwork::factory()->create();
        $artwork->subjects()->attach(Subject::factory()->create());

        try {
            DB::statement('delete from artworks where id = ?', [$artwork->id]);
            $this->fail('The database allowed the delete.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('foreign key constraint', strtolower($e->getMessage()));
        }

        $this->assertDatabaseHas('artworks', ['id' => $artwork->id]);
        $this->assertDatabaseCount('artwork_subject', 1);
    }

    public function test_the_database_also_refuses_to_delete_a_subject_that_is_in_use_or_a_used_category(): void
    {
        $artwork = Artwork::factory()->create();
        $subject = Subject::factory()->create();
        $artwork->subjects()->attach($subject);

        try {
            DB::table('subjects')->where('id', $subject->id)->delete();
            $this->fail('The database allowed deleting a subject in use.');
        } catch (QueryException) {
            // expected
        }

        try {
            DB::table('categories')->where('id', $artwork->category_id)->delete();
            $this->fail('The database allowed deleting a category in use.');
        } catch (QueryException) {
            // expected
        }

        $this->assertDatabaseHas('subjects', ['id' => $subject->id]);
        $this->assertDatabaseHas('categories', ['id' => $artwork->category_id]);
    }

    public function test_things_attached_to_a_listing_can_still_be_changed(): void
    {
        $artwork = Artwork::factory()->create();
        $subjects = Subject::factory()->count(2)->create();
        $artwork->subjects()->sync($subjects);
        $artwork->subjects()->sync([$subjects[0]->id]);
        $option = PrintOption::factory()->create(['artwork_id' => $artwork->id]);

        $option->delete();

        $this->assertCount(1, $artwork->fresh()->subjects);
        $this->assertDatabaseCount('print_options', 0);
    }

    public function test_a_photograph_cannot_be_force_deleted_removed_or_not(): void
    {
        $live = Photograph::factory()->create();
        $removed = Photograph::factory()->removed()->create();

        foreach ([$live, $removed] as $photo) {
            foreach (['forceDelete', 'forceDeleteQuietly'] as $method) {
                try {
                    $photo->{$method}();
                    $this->fail("{$method}() was allowed.");
                } catch (PermanentDeletionException) {
                    // expected
                }
            }

            $this->assertDatabaseHas('photographs', ['id' => $photo->id]);
        }
    }

    public function test_the_database_refuses_to_delete_a_listing_or_page_that_has_photographs(): void
    {
        $artwork = Artwork::factory()->create();
        $page = Page::factory()->create();
        Photograph::factory()->removed()->create(['artwork_id' => $artwork->id]);
        Photograph::factory()->forPage($page)->create();

        foreach (['artworks' => $artwork->id, 'pages' => $page->id] as $table => $id) {
            try {
                DB::table($table)->where('id', $id)->delete();
                $this->fail("The database allowed deleting from {$table}.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('foreign key constraint', strtolower($e->getMessage()));
            }
        }

        $this->assertDatabaseCount('photographs', 2);
    }

    public function test_a_photograph_belongs_to_exactly_one_piece_or_page(): void
    {
        $artwork = Artwork::factory()->create();
        $page = Page::factory()->create();

        foreach ([['artwork_id' => $artwork->id, 'page_id' => $page->id], ['artwork_id' => null, 'page_id' => null]] as $owners) {
            try {
                Photograph::factory()->create($owners);
                $this->fail('A photograph was saved with owners '.json_encode($owners).'.');
            } catch (QueryException) {
                // expected
            }
        }

        $this->assertDatabaseCount('photographs', 0);
    }

    /**
     * The sweep: every studio route that answers DELETE for a listing, a
     * page or a photograph, called by the owner, leaves the row in place.
     */
    public function test_no_studio_route_permanently_deletes_a_listing_page_or_photograph(): void
    {
        foreach (['originals', 'derivatives', 'public', 'temp'] as $disk) {
            Storage::fake((string) config("photos.disks.{$disk}"));
        }

        $owner = User::factory()->owner()->create();
        $artwork = Artwork::factory()->create();
        $page = Page::factory()->create();
        $artworkPhoto = Photograph::factory()->create(['artwork_id' => $artwork->id]);
        $pagePhoto = Photograph::factory()->forPage($page)->create();

        $routes = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => in_array('DELETE', $route->methods(), true))
            ->filter(fn (Route $route) => (bool) preg_match('#^studio/(artwork|pages)/#', $route->uri()))
            // Photographs first: a page in the trash no longer answers for its photographs.
            ->sortByDesc(fn (Route $route) => strlen($route->uri()));
        // A piece and a page to the trash. Photographs have no DELETE route
        // of their own: they are removed in their piece's or page's save.
        $this->assertGreaterThanOrEqual(2, $routes->count());

        foreach ($routes as $route) {
            $url = '/'.strtr($route->uri(), [
                '{artwork}' => (string) $artwork->id,
                '{page}' => (string) $page->id,
                '{photo}' => (string) (str_starts_with($route->uri(), 'studio/artwork') ? $artworkPhoto->id : $pagePhoto->id),
            ]);
            $this->assertStringNotContainsString('{', $url, "Add how to fill {$route->uri()}.");

            $version = str_contains($url, '/photos/')
                ? (int) (str_starts_with($url, '/studio/artwork') ? Artwork::query()->whereKey($artwork->id)->value('lock_version') : Page::query()->whereKey($page->id)->value('lock_version'))
                : (int) Page::withTrashed()->whereKey($page->id)->value('lock_version');

            $this->actingAs($owner)->deleteJson($url, ['lock_version' => $version]);
        }

        $this->assertNotNull(Photograph::withTrashed()->find($artworkPhoto->id));
        $this->assertNotNull(Photograph::withTrashed()->find($pagePhoto->id));
        $this->assertSoftDeleted('pages', ['id' => $page->id]);
        $this->assertDatabaseHas('artworks', ['id' => $artwork->id]);
    }
}
