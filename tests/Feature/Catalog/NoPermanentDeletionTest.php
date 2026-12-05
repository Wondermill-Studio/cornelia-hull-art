<?php

namespace Tests\Feature\Catalog;

use App\Models\Artwork;
use App\Models\Exceptions\PermanentDeletionException;
use App\Models\Page;
use App\Models\PrintOption;
use App\Models\Subject;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
}
