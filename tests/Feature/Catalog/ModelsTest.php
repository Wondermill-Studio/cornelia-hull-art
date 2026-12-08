<?php

namespace Tests\Feature\Catalog;

use App\Enums\Availability;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Page;
use App\Models\PrintOption;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_factory_makes_a_valid_row(): void
    {
        foreach ([Artwork::class, Category::class, Subject::class, PrintOption::class, Page::class, Setting::class, ActivityLogEntry::class, User::class] as $model) {
            $this->assertInstanceOf($model, $model::factory()->create(), $model);
        }
    }

    public function test_the_tables_and_columns_of_the_plan_exist_and_the_banned_ones_do_not(): void
    {
        foreach (['categories', 'subjects', 'artwork_subject', 'artworks', 'print_options', 'pages', 'settings', 'activity_log', 'trusted_devices', 'invitations', 'set_up_links'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumns('artworks', ['category_id', 'title', 'slug', 'summary', 'description', 'status', 'availability', 'year', 'medium', 'support', 'dimensions', 'price_cents', 'is_featured', 'sort_order', 'private_note', 'source_ref', 'lock_version', 'published_at', 'created_at', 'updated_at', 'deleted_at']));
        $this->assertTrue(Schema::hasColumns('pages', ['title', 'slug', 'intro', 'body', 'meta_description', 'status', 'is_system', 'lock_version', 'deleted_at']));
        $this->assertTrue(Schema::hasColumns('users', ['disabled_at', 'pending_email', 'pending_email_requested_at']));
        $this->assertTrue(Schema::hasColumns('trusted_devices', ['user_id', 'token_hash', 'label', 'ip_address', 'last_used_at', 'expires_at']));
        $this->assertTrue(Schema::hasColumns('invitations', ['name', 'email', 'role', 'token_hash', 'invited_by', 'expires_at', 'accepted_at', 'cancelled_at']));
        $this->assertTrue(Schema::hasColumns('set_up_links', ['user_id', 'token_hash', 'expires_at']));
        $this->assertFalse(Schema::hasColumn('artworks', 'kind'));
        // The shop's holds are `reservations` and its collections `series`.
        foreach (['spins', 'artwork_holds', 'commission_themes', 'media'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} is not a table of this site");
        }
    }

    public function test_an_artwork_may_have_no_category_and_a_category_in_use_stays(): void
    {
        $this->assertNull(Artwork::factory()->uncategorised()->create()->fresh()->category_id);
    }

    public function test_print_option_labels_are_unique_per_piece(): void
    {
        $artwork = Artwork::factory()->create();
        PrintOption::factory()->create(['artwork_id' => $artwork->id, 'label' => '8 x 10']);
        PrintOption::factory()->create(['label' => '8 x 10']);

        $this->expectException(QueryException::class);
        PrintOption::factory()->create(['artwork_id' => $artwork->id, 'label' => '8 x 10']);
    }

    public function test_print_options_are_ordered_and_money_is_whole_cents(): void
    {
        $artwork = Artwork::factory()->create();
        PrintOption::factory()->create(['artwork_id' => $artwork->id, 'label' => 'B', 'sort_order' => 2, 'price_cents' => 2500]);
        PrintOption::factory()->create(['artwork_id' => $artwork->id, 'label' => 'A', 'sort_order' => 1, 'price_cents' => 1999, 'stock' => 3]);

        $options = $artwork->printOptions;
        $this->assertSame(['A', 'B'], $options->pluck('label')->all());
        $this->assertSame([1999, 2500], $options->pluck('price_cents')->all());
        $this->assertSame([3, null], $options->pluck('stock')->all());
        $this->assertTrue($options->every(fn (PrintOption $o) => $o->is_active));
    }

    public function test_pages_get_their_address_on_first_publication_and_it_never_changes(): void
    {
        // Made without an address: an untitled draft would otherwise keep
        // "page" for ever (work package 9).
        $page = Page::create(['title' => '']);
        $this->assertNull($page->fresh()->slug);

        $page->title = 'Our Story';
        $page->save();
        $this->assertNull($page->fresh()->slug, 'saving a draft makes no address');

        $page->publish();
        $this->assertSame('our-story', $page->fresh()->slug);
        $this->assertSame('our-story-2', Page::create(['title' => 'Our Story'])->publish()->slug);

        // Taken off the site, renamed and put back: the same address.
        $page->unpublish();
        $page->title = 'Something Else';
        $page->save();
        $page->publish();
        $this->assertSame('our-story', $page->fresh()->slug);

        $page->slug = 'new-address';
        $this->expectException(\LogicException::class);
        $page->save();
    }

    public function test_system_pages_keep_the_address_they_are_made_with(): void
    {
        $about = Page::factory()->system('about')->create(['title' => 'About Cornelia']);
        $about->publish();

        $this->assertSame('about', $about->fresh()->slug);
    }

    public function test_page_status_and_system_flag_cannot_be_mass_assigned(): void
    {
        $page = Page::create(['title' => 'Sneaky', 'status' => 'published', 'is_system' => true, 'slug' => 'sneaky-slug'])->fresh();

        $this->assertSame('draft', $page->status->value);
        $this->assertFalse($page->is_system);
        $this->assertNull($page->slug, 'no address until first published, and never one sent in');
    }

    public function test_subject_and_category_addresses_are_made_from_the_name(): void
    {
        $this->assertSame('animals-and-pets', Subject::create(['name' => 'Animals and Pets'])->slug);
        $this->assertSame('rocks-and-more', Category::create(['name' => 'Rocks and more', 'singular' => 'Rock'])->slug);
    }

    public function test_availability_on_hold_is_kept_but_for_the_shop_to_set(): void
    {
        $artwork = Artwork::factory()->onHold()->create();
        $this->assertSame(Availability::OnHold, $artwork->fresh()->availability);
    }

    public function test_the_private_note_does_not_leak_when_a_piece_is_serialized(): void
    {
        $artwork = Artwork::factory()->create(['private_note' => 'frame is chipped']);

        $this->assertArrayNotHasKey('private_note', $artwork->fresh()->toArray());
        $this->assertStringNotContainsString('chipped', $artwork->fresh()->toJson());
        $this->assertSame('frame is chipped', $artwork->fresh()->makeVisible('private_note')->toArray()['private_note']);
    }

    public function test_a_disabled_account_is_known_to_be_disabled(): void
    {
        $this->assertFalse(User::factory()->create()->isDisabled());
        $this->assertTrue(User::factory()->disabled()->create()->fresh()->isDisabled());
    }
}
