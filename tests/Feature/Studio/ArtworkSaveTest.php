<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Models\Subject;
use App\Models\User;
use App\Saving\ArtworkForm;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;
use Throwable;

/**
 * The save contract as the artwork editor and wizard use it (work packages
 * 7 and 8, plan section 7's Draft/Published table): one form, the version
 * check, replays by save id, draft and publish validation, photographs
 * arranged through the save (staged ones adopted only by Save on a piece
 * on the site, or let go by Discard), and prints.
 */
class ArtworkSaveTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return TestResponse<Response>
     */
    private function saveAs(?User $user, Artwork $piece, array $values, ?int $lockVersion = null, ?string $saveId = null): TestResponse
    {
        if ($user !== null) {
            $this->actingAs($user);
        }

        return $this->putJson("/studio/artwork/{$piece->id}", [
            'save_id' => $saveId ?? (string) Str::uuid(),
            'lock_version' => $lockVersion ?? $this->version($piece),
            'values' => $values,
        ]);
    }

    /**
     * The whole state as the editor sends it: what is stored, with $changes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function values(Artwork $piece, array $changes = []): array
    {
        return [...app(ArtworkForm::class)->values(Artwork::withTrashed()->findOrFail($piece->id)), ...$changes];
    }

    private function version(Artwork $piece): int
    {
        return (int) Artwork::withTrashed()->whereKey($piece->id)->value('lock_version');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Artwork $piece): array
    {
        return (array) DB::table('artworks')->where('id', $piece->id)->first();
    }

    private function activityCount(ActivityAction $action): int
    {
        return DB::table('activity_log')->where('action', $action->value)->count();
    }

    /**
     * @return array{id: int, label: string, alt_text: string, replaces: int|null}
     */
    private function item(Photograph $photo, string $alt = 'A fox on a stone', ?int $replaces = null): array
    {
        return ['id' => $photo->id, 'label' => $photo->label ?? '', 'alt_text' => $alt, 'replaces' => $replaces];
    }

    /**
     * A piece ready to go on the site: titled, in a collection, with one
     * prepared photograph that is described.
     */
    private function readyPiece(): Artwork
    {
        $piece = Artwork::factory()->create(['title' => 'Sleeping fox']);
        $photo = $this->upload($this->editor, $piece);
        $photo->forceFill(['alt_text' => 'A fox asleep on a round stone'])->save();

        return $piece->refresh();
    }

    public function test_the_editor_receives_the_stored_state_its_version_and_its_choices(): void
    {
        $category = Category::factory()->create(['name' => 'Stones', 'singular' => 'Stone']);
        $subject = Subject::factory()->create(['name' => 'Foxes']);
        $piece = Artwork::factory()->create([
            'title' => 'Sleeping fox', 'category_id' => $category->id, 'summary' => null,
            'price_cents' => 12050, 'availability' => Availability::Available, 'private_note' => 'Chipped',
        ]);
        $piece->subjects()->attach($subject);
        $print = PrintOption::factory()->for($piece)->create(['label' => 'A4', 'price_cents' => 4500, 'stock' => null]);

        $this->actingAs($this->editor)
            ->get("/studio/artwork/{$piece->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->component('studio/artwork/edit')
                ->where('piece.id', $piece->id)
                ->where('piece.lock_version', 0)
                ->where('piece.values.title', 'Sleeping fox')
                ->where('piece.values.category_id', $category->id)
                ->where('piece.values.subjects', [$subject->id])
                ->where('piece.values.summary', '')
                ->where('piece.values.price', '120.50')
                ->where('piece.values.availability', 'available')
                ->where('piece.values.private_note', 'Chipped')
                ->where('piece.values.prints', [['id' => $print->id, 'label' => 'A4', 'price' => '45', 'stock' => '']])
                ->where('piece.values.photos', [])
                ->where('piece.values.removed_photos', [])
                ->where('piece.status', 'draft')
                ->where('piece.slug', null)
                ->has('piece.photo_details.photos', 0)
                ->where('options.categories.0.name', 'Stones')
                ->where('options.subjects.0.name', 'Foxes')
                ->has('options.availability', count(Availability::studioChoices()))
                ->where('limits.title', ArtworkForm::TITLE_MAX)
                ->where('limits.prints', ArtworkForm::PRINTS_MAX));
    }

    public function test_a_draft_save_stores_every_field_cleaned_and_answers_with_the_new_version(): void
    {
        $category = Category::factory()->create();
        $subjects = Subject::factory()->count(2)->create();
        $piece = Artwork::factory()->create(['title' => '', 'category_id' => null]);
        $saveId = (string) Str::uuid();

        $this->saveAs($this->editor, $piece, $this->values($piece, [
            'title' => '  Sleeping fox  ',
            'category_id' => $category->id,
            'subjects' => [$subjects[1]->id, $subjects[0]->id],
            'summary' => '',
            'year' => 'about 2010',
            'medium' => 'Acrylic',
            'support' => 'Beach stone',
            'dimensions' => '8 x 6 cm',
            'description' => '<p>Found at <strong>low tide</strong>.</p><script>alert(1)</script>',
            'availability' => 'available',
            'price' => '$1,200.5',
            'is_featured' => true,
            'private_note' => 'Kept in the blue box',
        ]), saveId: $saveId)
            ->assertOk()
            ->assertJsonPath('outcome', 'saved')
            ->assertJsonPath('record.lock_version', 1)
            ->assertJsonPath('record.values.title', 'Sleeping fox')
            ->assertJsonPath('record.values.subjects', $subjects->pluck('id')->sort()->values()->all())
            ->assertJsonPath('record.values.description', '<p>Found at <strong>low tide</strong>.</p>')
            ->assertJsonPath('record.values.price', '1200.50')
            ->assertJsonPath('record.status', 'draft');

        $row = $this->row($piece);
        $this->assertSame('Sleeping fox', $row['title']);
        $this->assertNull($row['summary']);
        $this->assertSame(120050, (int) $row['price_cents']);
        $this->assertSame('available', $row['availability']);
        $this->assertSame(1, (int) $row['is_featured']);
        $this->assertSame($saveId, $row['last_save_id']);
        // A draft's autosaves are not logged; nothing is on the site.
        $this->assertSame(0, $this->activityCount(ActivityAction::Changed));
    }

    public function test_a_replayed_save_is_answered_as_saved_and_not_applied_twice(): void
    {
        $piece = Artwork::factory()->create(['title' => 'Start']);
        $saveId = (string) Str::uuid();
        $values = $this->values($piece, ['title' => 'Once', 'prints' => [['id' => null, 'label' => 'A4', 'price' => '45', 'stock' => '']]]);

        $this->saveAs($this->editor, $piece, $values, 0, $saveId)->assertOk();
        $after = $this->row($piece);
        $this->travel(5)->minutes();

        $this->saveAs($this->editor, $piece, $values, 0, $saveId)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('record.lock_version', 1);

        $this->assertSame($after, $this->row($piece));
        $this->assertSame(1, PrintOption::query()->where('artwork_id', $piece->id)->count(), 'The print was added once.');
    }

    public function test_a_save_on_an_old_version_writes_nothing_and_answers_with_the_current_state(): void
    {
        $piece = Artwork::factory()->create(['title' => 'Current']);
        DB::table('artworks')->where('id', $piece->id)->update(['lock_version' => 3]);
        $before = $this->row($piece);

        $this->saveAs($this->editor, $piece, $this->values($piece, ['title' => 'From another tab']), 2)
            ->assertStatus(409)
            ->assertJsonPath('outcome', 'conflict')
            ->assertJsonPath('record.lock_version', 3)
            ->assertJsonPath('record.values.title', 'Current');

        $this->assertSame($before, $this->row($piece));
    }

    public function test_a_draft_saves_its_valid_fields_and_says_which_were_not(): void
    {
        $piece = Artwork::factory()->create(['title' => 'Kept', 'price_cents' => null]);

        $this->saveAs($this->editor, $piece, $this->values($piece, ['title' => 'New title', 'price' => 'about a hundred']))
            ->assertStatus(422)
            ->assertJsonPath('outcome', 'invalid')
            ->assertJsonPath('errors.price.0', 'The price must be a number, such as 120.')
            ->assertJsonPath('unsaved_fields', ['price'])
            ->assertJsonPath('record.values.title', 'New title');

        $this->assertSame('New title', $piece->fresh()?->title);
        $this->assertNull($piece->fresh()?->price_cents);
    }

    public function test_putting_a_piece_on_the_site_says_plainly_what_is_missing(): void
    {
        $piece = Artwork::factory()->uncategorised()->create(['title' => '']);
        $undescribed = $this->upload($this->editor, $piece);

        $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $this->version($piece)])
            ->assertStatus(422)
            ->assertJsonPath('outcome', 'invalid')
            ->assertJsonPath('message', 'The piece can’t go on the site yet.')
            ->assertJsonPath('errors.title.0', 'Give the piece a title.')
            ->assertJsonPath('errors.category_id.0', 'Choose which collection the piece belongs to.')
            ->assertJsonPath('errors', fn (array $errors) => ($errors['photos.0.alt_text'][0] ?? null) === 'Describe what this photo shows, for people who cannot see it.');

        $this->assertSame(ListingStatus::Draft, $piece->fresh()?->status);
        $this->assertSame(0, $this->activityCount(ActivityAction::Published));

        // No photograph at all.
        $bare = Artwork::factory()->create(['title' => 'Bare']);
        $this->postJson("/studio/artwork/{$bare->id}/publish", ['lock_version' => 0])
            ->assertStatus(422)
            ->assertJsonPath('errors.photos.0', 'Add at least one photo of the piece.');

        // A photograph whose sizes are not made yet does not count.
        $undescribed->forceFill(['alt_text' => 'A fox'])->save();
        $piece->forceFill(['title' => 'Fox', 'category_id' => Category::factory()->create()->id])->save();
        Photograph::query()->whereKey($undescribed->id)->update(['sizes_state' => 'pending']);
        $this->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $this->version($piece)])
            ->assertStatus(422)
            ->assertJsonPath('errors.photos.0', fn (string $message) => str_contains($message, 'ready'));

        // Available with no price.
        $priced = $this->readyPiece();
        $priced->forceFill(['availability' => Availability::Available, 'price_cents' => null])->save();
        $this->actingAs($this->editor)->postJson("/studio/artwork/{$priced->id}/publish", ['lock_version' => $this->version($priced)])
            ->assertStatus(422)
            ->assertJsonPath('errors.price.0', 'Give a price, because the piece is marked Available.');
    }

    public function test_putting_a_piece_on_the_site_fixes_its_address_and_shows_its_photographs(): void
    {
        $piece = $this->readyPiece();
        $photo = $piece->photographs()->firstOrFail();
        $this->assertSame([], $this->publicFilesOf($photo), 'A draft’s photographs are private.');

        $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => 3])
            ->assertStatus(409);

        $this->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $this->version($piece)])
            ->assertOk()
            ->assertJsonPath('record.status', 'published')
            ->assertJsonPath('record.slug', 'sleeping-fox');
        $this->assertNotSame([], $this->publicFilesOf($photo));
        $this->assertSame(1, $this->activityCount(ActivityAction::Published));

        // A new title does not move the address.
        $piece->refresh();
        $this->saveAs($this->editor, $piece, $this->values($piece, ['title' => 'Fox asleep']))->assertOk();
        $this->postJson("/studio/artwork/{$piece->id}/unpublish", ['lock_version' => $this->version($piece)])
            ->assertOk()->assertJsonPath('record.status', 'draft');
        $this->assertSame([], $this->publicFilesOf($photo), 'Taken off the site, its photographs are withdrawn.');
        $this->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $this->version($piece)])
            ->assertOk()->assertJsonPath('record.slug', 'sleeping-fox');

        $this->postJson("/studio/artwork/{$piece->id}/archive", ['lock_version' => $this->version($piece)])
            ->assertOk()
            ->assertJsonPath('record.status', 'archived')
            ->assertJsonPath('record.status_label', 'Hidden');
        $this->assertSame([], $this->publicFilesOf($photo));
        $this->assertSame(1, $this->activityCount(ActivityAction::Hidden));
        $this->assertSame(1, $this->activityCount(ActivityAction::Unpublished));
    }

    public function test_a_piece_on_the_site_is_saved_whole_or_not_at_all(): void
    {
        $piece = $this->readyPiece();
        $piece->publish();
        $before = $this->row($piece->refresh());

        $this->saveAs($this->editor, $piece, $this->values($piece, ['title' => '', 'summary' => 'A valid new sentence']))
            ->assertStatus(422)
            ->assertJsonPath('errors.title.0', 'Give the piece a title.')
            ->assertJsonPath('saved_fields', [])
            ->assertJsonPath('record.values.title', 'Sleeping fox');

        $this->assertSame($before, $this->row($piece));

        $this->saveAs($this->editor, $piece, $this->values($piece, ['summary' => 'A valid new sentence']))->assertOk();
        $this->assertSame(1, $this->activityCount(ActivityAction::Changed), 'A saved change on the site is logged.');
    }

    public function test_the_sentence_can_be_kept_for_the_home_page_alone(): void
    {
        // D-300: a tick beside the sentence. Off for every piece until she
        // ticks it, and saved like any other field.
        $piece = $this->readyPiece();
        $this->assertFalse($piece->refresh()->summary_featured_only);

        $this->saveAs($this->editor, $piece, $this->values($piece, ['summary_featured_only' => true]))
            ->assertOk()
            ->assertJsonPath('record.values.summary_featured_only', true);
        $this->assertTrue($piece->refresh()->summary_featured_only);

        // Another field saved afterwards leaves it as it is.
        $this->saveAs($this->editor, $piece, $this->values($piece, ['summary' => 'A new sentence']))->assertOk();
        $this->assertTrue($piece->refresh()->summary_featured_only);
        $this->assertSame('A new sentence', $piece->summary);

        $this->saveAs($this->editor, $piece, $this->values($piece, ['summary_featured_only' => false]))
            ->assertOk()
            ->assertJsonPath('record.values.summary_featured_only', false);
        $this->assertFalse($piece->refresh()->summary_featured_only);

        $this->saveAs($this->editor, $piece, $this->values($piece, ['summary_featured_only' => 'perhaps']))
            ->assertStatus(422)
            ->assertJsonPath('errors.summary_featured_only.0', 'Choose yes or no.');
    }

    public function test_a_photo_added_to_a_piece_on_the_site_stays_private_until_save_adopts_it(): void
    {
        $piece = $this->readyPiece();
        $piece->publish();
        $cover = $piece->photographs()->firstOrFail();
        $version = $this->version($piece);

        $added = $this->upload($this->editor, $piece->refresh());
        $this->assertSame(PhotoState::Staged, $added->refresh()->state);
        $this->assertSame($version, $this->version($piece), 'An upload does not move the version under the editor.');
        $this->assertSame([], $this->publicFilesOf($added));

        // An unrelated save that does not list it leaves it waiting.
        $this->saveAs($this->editor, $piece, $this->values($piece, ['summary' => 'New']))->assertOk();
        $this->assertSame(PhotoState::Staged, $added->refresh()->state);
        $this->assertSame([], $this->publicFilesOf($added));

        // Save with it listed, first: adopted, the new cover, public.
        $this->saveAs($this->editor, $piece, $this->values($piece, [
            'photos' => [$this->item($added, 'The fox from above'), $this->item($cover, 'A fox asleep on a round stone')],
        ]))
            ->assertOk()
            ->assertJsonPath('record.values.photos.0.id', $added->id)
            ->assertJsonPath('record.values.photos.1.id', $cover->id);

        $this->assertSame(PhotoState::Live, $added->refresh()->state);
        $this->assertSame('The fox from above', $added->alt_text);
        $this->assertLessThan($cover->refresh()->position, $added->position);
        $this->assertNotSame([], $this->publicFilesOf($added));
    }

    public function test_discard_lets_go_of_photos_added_since_the_last_save_and_leaves_the_site_alone(): void
    {
        $piece = $this->readyPiece();
        $piece->publish();
        $cover = $piece->photographs()->firstOrFail();
        $public = $this->publicFiles();
        $added = $this->upload($this->editor, $piece->refresh());
        $version = $this->version($piece);

        $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$piece->id}/discard", ['lock_version' => $version - 1])
            ->assertStatus(409);

        $this->postJson("/studio/artwork/{$piece->id}/discard", ['lock_version' => $version])
            ->assertOk()
            ->assertJsonPath('outcome', 'saved')
            ->assertJsonPath('record.lock_version', $version + 1)
            ->assertJsonPath('record.values.photos', [['id' => $cover->id, 'label' => $cover->label ?? '', 'caption' => '', 'face' => null, 'alt_text' => 'A fox asleep on a round stone', 'replaces' => null]]);

        $this->assertTrue($added->refresh()->trashed(), 'Discarded photos are removed, not deleted.');
        $this->assertSame($public, $this->publicFiles());
        $this->assertSame(PhotoState::Live, $cover->refresh()->state);

        // Nothing waiting: the version stays where it is.
        $this->postJson("/studio/artwork/{$piece->id}/discard", ['lock_version' => $version + 1])
            ->assertOk()
            ->assertJsonPath('record.lock_version', $version + 1);
    }

    public function test_a_photographs_caption_is_saved_apart_from_her_label_for_it(): void
    {
        $piece = $this->readyPiece();
        $photo = $piece->photographs()->firstOrFail();
        $photo->forceFill(['label' => 'crop 2, retake'])->save();

        // The editor is given both, and how long a caption may be.
        $this->actingAs($this->editor)->get("/studio/artwork/{$piece->id}/edit")->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->where('piece.values.photos.0.label', 'crop 2, retake')
                ->where('piece.values.photos.0.caption', '')
                ->where('piece.photo_details.photos.0.label', 'crop 2, retake')
                ->where('piece.photo_details.photos.0.caption', null)
                ->where('limits.photoCaption', 200));

        $listed = fn (array $with = []) => $this->values($piece, ['photos' => [[...$this->item($photo, 'A fox asleep on a round stone'), ...$with]]]);

        // Saved as she typed it, tidied; the label is as it was.
        $this->saveAs($this->editor, $piece, $listed(['caption' => "  The fox,\n from above "]))
            ->assertOk()
            ->assertJsonPath('record.values.photos.0.caption', 'The fox, from above')
            ->assertJsonPath('record.values.photos.0.label', 'crop 2, retake')
            ->assertJsonPath('record.photo_details.photos.0.caption', 'The fox, from above');
        $this->assertSame(['crop 2, retake', 'The fox, from above'], [$photo->refresh()->label, $photo->caption]);

        // A list without the field (a page from before it) changes no caption.
        $this->saveAs($this->editor, $piece, $listed())->assertOk();
        $this->assertSame('The fox, from above', $photo->refresh()->caption);

        // Changing the label does not touch the caption, nor the other way.
        $this->saveAs($this->editor, $piece, $listed(['label' => 'keeper', 'caption' => 'The fox, from above']))->assertOk();
        $this->assertSame(['keeper', 'The fox, from above'], [$photo->refresh()->label, $photo->caption]);

        // Too long is refused in plain words, and nothing of it is kept.
        $this->saveAs($this->editor, $piece, $listed(['label' => 'keeper', 'caption' => str_repeat('a', 201)]))
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => ($errors['photos.0.caption'][0] ?? null) === 'Keep the caption to 200 characters or fewer.');
        $this->assertSame('The fox, from above', $photo->refresh()->caption);

        // Emptied: no caption again.
        $this->saveAs($this->editor, $piece, $listed(['label' => 'keeper', 'caption' => '']))
            ->assertOk()
            ->assertJsonPath('record.values.photos.0.caption', '');
        $this->assertSame(['keeper', null], [$photo->refresh()->label, $photo->caption]);
    }

    public function test_a_replacement_on_a_piece_on_the_site_takes_the_old_ones_place_only_at_save(): void
    {
        $piece = $this->readyPiece();
        $piece->publish();
        $old = $piece->photographs()->firstOrFail();
        $old->forceFill(['label' => 'Front'])->save();
        $oldFiles = $this->publicFilesOf($old);
        $new = $this->upload($this->editor, $piece->refresh());

        $this->saveAs($this->editor, $piece, $this->values($piece, [
            'photos' => [['id' => $new->id, 'label' => 'Front', 'alt_text' => 'A fox asleep on a round stone', 'replaces' => $old->id]],
        ]))
            ->assertOk()
            ->assertJsonPath('record.values.photos', [['id' => $new->id, 'label' => 'Front', 'caption' => '', 'face' => null, 'alt_text' => 'A fox asleep on a round stone', 'replaces' => null]])
            ->assertJsonPath('record.photo_details.removed.0.id', $old->id);

        $this->assertTrue($old->refresh()->trashed());
        $this->assertSame(PhotoState::Live, $new->refresh()->state);
        $this->assertNotSame([], $this->publicFilesOf($new));
        $this->assertSame([], array_values(array_intersect($oldFiles, $this->publicFiles())), 'The old photo left the site.');
    }

    public function test_photos_are_removed_restored_and_reordered_through_the_save(): void
    {
        $piece = Artwork::factory()->create(['title' => 'Three']);
        [$a, $b, $c] = [$this->upload($this->editor, $piece), $this->upload($this->editor, $piece), $this->upload($this->editor, $piece)];

        $this->saveAs($this->editor, $piece, $this->values($piece, [
            'photos' => [$this->item($c), $this->item($a)],
            'removed_photos' => [$b->id],
        ]))->assertOk()->assertJsonPath('record.values.photos.0.id', $c->id);

        $this->assertTrue($b->refresh()->trashed());
        $this->assertNotNull(Photograph::withTrashed()->find($b->id), 'Removed, never deleted.');

        // A photo missing from the list but not named as removed is kept
        // (another upload may have arrived meanwhile).
        $this->saveAs($this->editor, $piece, $this->values($piece, ['photos' => [$this->item($a)]]))->assertOk();
        $this->assertFalse($c->refresh()->trashed());

        // Restored by listing it again.
        $this->saveAs($this->editor, $piece, $this->values($piece, [
            'photos' => [$this->item($a), $this->item($c), $this->item($b)],
        ]))
            ->assertOk()
            ->assertJsonPath('record.values.photos.2.id', $b->id)
            ->assertJsonPath('record.photo_details.removed', []);
        $this->assertFalse($b->refresh()->trashed());

        // A photograph of another piece is refused.
        $other = $this->upload($this->editor, Artwork::factory()->create());
        $this->saveAs($this->editor, $piece, $this->values($piece, ['photos' => [$this->item($other)]]))
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => isset($errors['photos.0.id']));
        $this->assertNotSame($piece->id, $other->refresh()->artwork_id);
    }

    public function test_prints_are_added_changed_reordered_and_removed_through_the_save(): void
    {
        $piece = Artwork::factory()->create();
        $small = PrintOption::factory()->for($piece)->create(['label' => 'Small', 'price_cents' => 2000, 'sort_order' => 0]);
        $large = PrintOption::factory()->for($piece)->create(['label' => 'Large', 'price_cents' => 6000, 'sort_order' => 1]);

        $this->saveAs($this->editor, $piece, $this->values($piece, ['prints' => [
            ['id' => $large->id, 'label' => 'Small', 'price' => '65', 'stock' => '10'],
            ['id' => $small->id, 'label' => 'Large', 'price' => '25.50', 'stock' => ''],
            ['id' => null, 'label' => 'A4', 'price' => '$45', 'stock' => ''],
        ]]))
            ->assertOk()
            ->assertJsonPath('record.values.prints.0', ['id' => $large->id, 'label' => 'Small', 'price' => '65', 'stock' => '10'])
            ->assertJsonPath('record.values.prints.1', ['id' => $small->id, 'label' => 'Large', 'price' => '25.50', 'stock' => ''])
            ->assertJsonPath('record.values.prints.2.label', 'A4');

        // The new print is sent again without its number by the next save
        // made before the editor reloads: it is the same print.
        $this->saveAs($this->editor, $piece, $this->values($piece, ['prints' => [
            ['id' => $large->id, 'label' => 'Small', 'price' => '65', 'stock' => '10'],
            ['id' => null, 'label' => 'a4', 'price' => '45', 'stock' => '3'],
        ]]))->assertOk();

        $prints = PrintOption::query()->where('artwork_id', $piece->id)->orderBy('sort_order')->get();
        $this->assertSame(['Small', 'a4'], $prints->pluck('label')->all());
        $this->assertSame([6500, 4500], $prints->pluck('price_cents')->all());
        $this->assertSame([10, 3], $prints->pluck('stock')->all());
        $this->assertNull(PrintOption::query()->find($small->id), 'A removed print row is gone.');
    }

    public function test_prints_are_refused_in_plain_words(): void
    {
        $piece = Artwork::factory()->create();

        $this->saveAs($this->editor, $piece, $this->values($piece, ['prints' => [
            ['id' => null, 'label' => 'A4', 'price' => 'forty', 'stock' => ''],
            ['id' => null, 'label' => 'a4', 'price' => '45', 'stock' => 'lots'],
            ['id' => null, 'label' => '', 'price' => '', 'stock' => ''],
        ]]))
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => ($errors['prints.0.price'][0] ?? null) === 'The price must be a number, such as 120.'
                && ($errors['prints.1.label'][0] ?? null) === 'Two prints have the same size. Give each a different one.'
                && str_contains($errors['prints.1.stock'][0] ?? '', 'whole number')
                && ($errors['prints.2.label'][0] ?? null) === 'Say what this print is, such as “A4” or “Small, 20 x 25 cm”.'
                && ($errors['prints.2.price'][0] ?? null) === 'Give this print a price.')
            ->assertJsonPath('unsaved_fields', ['prints']);

        $this->assertSame(0, PrintOption::query()->where('artwork_id', $piece->id)->count());

        $elsewhere = PrintOption::factory()->for(Artwork::factory())->create();
        $this->saveAs($this->editor, $piece, $this->values($piece, ['prints' => [
            ['id' => $elsewhere->id, 'label' => 'Stolen', 'price' => '1', 'stock' => ''],
        ]]))->assertStatus(422)->assertJsonPath('errors', fn (array $errors) => isset($errors['prints.0.id']));
        $this->assertNotSame('Stolen', $elsewhere->refresh()->label);
    }

    /**
     * Two print sizes the validator would call different but the unique
     * index (artwork_id, label) calls the same, by its accent- and
     * case-insensitive collation: refused in words beside the second, and
     * in a draft the rest of the same save is still stored (independent
     * review of 7773a05).
     */
    public function test_print_sizes_the_database_calls_the_same_are_refused_in_words_and_the_rest_is_saved(): void
    {
        $piece = Artwork::factory()->create(['title' => 'Prints', 'availability' => Availability::NotForSale]);

        $this->saveAs($this->editor, $piece, $this->values($piece, [
            'summary' => 'Typed in the same autosave',
            'prints' => [
                ['id' => null, 'label' => 'Petite', 'price' => '10', 'stock' => ''],
                ['id' => null, 'label' => 'Grande', 'price' => '30', 'stock' => ''],
                ['id' => null, 'label' => ' PETITÉ ', 'price' => '20', 'stock' => ''],
            ],
        ]))
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => array_keys($errors) === ['prints.2.label']
                && $errors['prints.2.label'][0] === 'Two prints have the same size. Give each a different one.')
            ->assertJsonPath('unsaved_fields', ['prints']);

        $this->assertSame('Typed in the same autosave', $piece->refresh()->summary);
        $this->assertSame(0, PrintOption::query()->where('artwork_id', $piece->id)->count());

        // A size already stored, renamed to one the database calls the same
        // as a new row's: refused too, and nothing is half written.
        $kept = PrintOption::factory()->for($piece)->create(['label' => 'Medium', 'price_cents' => 2000, 'sort_order' => 0]);
        $this->saveAs($this->editor, $piece, $this->values($piece, ['prints' => [
            ['id' => $kept->id, 'label' => 'Médium', 'price' => '20', 'stock' => ''],
            ['id' => null, 'label' => 'medium', 'price' => '25', 'stock' => ''],
        ]]))->assertStatus(422)->assertJsonPath('errors', fn (array $errors) => isset($errors['prints.1.label']));
        $this->assertSame(['Medium'], PrintOption::query()->where('artwork_id', $piece->id)->pluck('label')->all());

        // Different sizes go through.
        $this->saveAs($this->editor, $piece, $this->values($piece, ['prints' => [
            ['id' => $kept->id, 'label' => 'Médium', 'price' => '20', 'stock' => ''],
            ['id' => null, 'label' => 'Petite', 'price' => '10', 'stock' => ''],
        ]]))->assertOk();
        $this->assertSame(['Médium', 'Petite'], PrintOption::query()->where('artwork_id', $piece->id)->orderBy('sort_order')->pluck('label')->all());
    }

    /**
     * Two print sizes the validator would call different but the database's
     * accent- and case-insensitive unique index calls the same: the whole
     * save answers in words, never with a server error, and the draft's
     * other fields are kept (independent review of 7773a05).
     */
    public function test_print_labels_that_differ_only_by_an_accent_are_refused_in_words_not_with_a_server_error(): void
    {
        $piece = Artwork::factory()->create(['title' => 'Prints', 'availability' => Availability::NotForSale]);
        $values = app(ArtworkForm::class)->values($piece);
        $values['prints'] = [
            ['id' => null, 'label' => 'Petite', 'price' => '10', 'stock' => ''],
            ['id' => null, 'label' => 'Petité', 'price' => '20', 'stock' => ''],
        ];
        $values['summary'] = 'A summary she typed in the same autosave';

        $response = $this->saveAs($this->editor, $piece, $values);

        $this->assertNotSame(500, $response->status(), 'The whole autosave failed with a server error.');
        $this->assertSame('A summary she typed in the same autosave', $piece->refresh()->summary, 'Valid draft fields were lost.');
    }

    /**
     * A new row (no number yet) with the size a stored print had, listed
     * before that print, which she renamed: the new row is a new print, and
     * the renamed one keeps its number (the guard in ArtworkForm::applyPrints).
     */
    public function test_a_new_print_with_an_old_size_listed_before_the_renamed_print_is_a_new_print(): void
    {
        $piece = Artwork::factory()->create();
        $a4 = PrintOption::factory()->for($piece)->create(['label' => 'A4', 'price_cents' => 4500, 'sort_order' => 0]);

        $this->saveAs($this->editor, $piece, $this->values($piece, ['prints' => [
            ['id' => null, 'label' => 'A4', 'price' => '50', 'stock' => ''],
            ['id' => $a4->id, 'label' => 'A3', 'price' => '45', 'stock' => ''],
        ]]))
            ->assertOk()
            ->assertJsonPath('record.values.prints.1', ['id' => $a4->id, 'label' => 'A3', 'price' => '45', 'stock' => '']);

        $prints = PrintOption::query()->where('artwork_id', $piece->id)->orderBy('sort_order')->get();
        $this->assertSame([['A4', 5000], ['A3', 4500]], $prints->map(fn (PrintOption $row) => [$row->label, $row->price_cents])->all());
        $this->assertNotSame($a4->id, $prints[0]->id);
        $this->assertSame($a4->id, $prints[1]->id);
    }

    /**
     * Every save answers with the prints as stored, each with its number,
     * so the editor can give a new row its number at once.
     */
    public function test_a_save_answers_with_the_number_of_each_new_print(): void
    {
        $piece = Artwork::factory()->create();

        $response = $this->saveAs($this->editor, $piece, $this->values($piece, ['prints' => [
            ['id' => null, 'label' => 'A4', 'price' => '45', 'stock' => ''],
        ]]))->assertOk();

        $this->assertSame(
            PrintOption::query()->where('artwork_id', $piece->id)->value('id'),
            $response->json('record.values.prints.0.id'),
        );
    }

    /**
     * A photograph both listed and named in `removed_photos` (she restored
     * it before the save that removed it went): listed wins. On a piece on
     * the site it stays public at the same address, never withdrawn and put
     * back.
     */
    public function test_a_photo_both_listed_and_removed_stays_and_keeps_its_public_address(): void
    {
        $piece = $this->readyPiece();
        $piece->publish();
        $cover = $piece->photographs()->firstOrFail();
        $public = $this->publicFilesOf($cover);
        $this->assertNotSame([], $public);
        $removedBefore = $this->activityCount(ActivityAction::PhotoRemoved);

        $this->saveAs($this->editor, $piece, $this->values($piece, [
            'summary' => 'Changed with the same save',
            'removed_photos' => [$cover->id],
        ]))->assertOk();

        $this->assertFalse($cover->refresh()->trashed());
        $this->assertSame($public, $this->publicFilesOf($cover), 'Its public address changed.');
        $this->assertSame($removedBefore, $this->activityCount(ActivityAction::PhotoRemoved), 'It was removed and put back.');
        $this->assertSame('Changed with the same save', $piece->refresh()->summary);
    }

    /**
     * What she may type as a price, and what each is read as, or the words
     * it is refused with (independent review of 7773a05: "12,50" was read
     * as 1250 dollars).
     *
     * @return array<string, array{0: string, 1: int|string}>
     */
    public static function prices(): array
    {
        $notAPrice = 'The price must be a number, such as 120.';
        $comma = 'Use a point before the cents, such as 12.50.';
        $limit = 'The price must be 1,000,000 or less.';

        return [
            'whole dollars' => ['120', 12000],
            'cents' => ['120.5', 12050],
            'two figures of cents' => ['0.99', 99],
            'a thousands comma' => ['1,200', 120000],
            'commas and cents' => ['1,200.50', 120050],
            'a dollar sign' => ['$85', 8500],
            'a dollar sign and spaces' => ['  $ 85.50 ', 8550],
            'the limit' => ['1,000,000', 100000000],
            'a decimal comma' => ['12,50', $comma],
            'a decimal comma, one figure' => ['1,2', $comma],
            'a decimal comma after one figure' => ['1,20', $comma],
            'a comma in the wrong place' => ['12,3456', $notAPrice],
            'a group of four' => ['1,2000', $notAPrice],
            'a comma after the point' => ['1.200,50', $notAPrice],
            'a space between figures' => ['1 200', $notAPrice],
            'three figures of cents' => ['12.505', $notAPrice],
            'words' => ['about a hundred', $notAPrice],
            'a minus' => ['-5', $notAPrice],
            'the sign after' => ['5$', $notAPrice],
            'over the limit' => ['1,000,000.01', $limit],
            'far over the limit' => ['99999999999999999999', $limit],
        ];
    }

    #[DataProvider('prices')]
    public function test_a_price_is_read_as_dollars_with_a_point_before_the_cents_or_refused_in_words(string $typed, int|string $expected): void
    {
        $piece = Artwork::factory()->create(['price_cents' => null]);
        $response = $this->saveAs($this->editor, $piece, $this->values($piece, [
            'price' => $typed,
            'prints' => [['id' => null, 'label' => 'A4', 'price' => $typed, 'stock' => '']],
        ]));

        if (is_int($expected)) {
            $response->assertOk();
            $this->assertSame($expected, $piece->refresh()->price_cents);
            $this->assertSame($expected, PrintOption::query()->where('artwork_id', $piece->id)->value('price_cents'));
            $this->assertSame($expected, ArtworkForm::cents($typed));

            return;
        }

        $response->assertStatus(422)
            ->assertJsonPath('errors.price.0', $expected)
            ->assertJsonPath('errors', fn (array $errors) => ($errors['prints.0.price'][0] ?? null) === $expected);
        $this->assertNull($piece->refresh()->price_cents);
        $this->assertSame(0, PrintOption::query()->where('artwork_id', $piece->id)->count());
    }

    /** "12,50" (a decimal comma) is never read as twelve hundred and fifty dollars. */
    public function test_a_decimal_comma_is_not_read_as_a_price_a_hundred_times_larger(): void
    {
        $this->assertNotSame(125000, ArtworkForm::cents('12,50'));
        $this->assertNotSame(1200, ArtworkForm::cents('1,2'));
    }

    public function test_a_price_of_nothing_is_refused_for_a_piece_on_sale_and_for_a_print(): void
    {
        // A draft may keep 0 while it is not for sale; a print never.
        $piece = $this->readyPiece();
        $this->saveAs($this->editor, $piece, $this->values($piece, [
            'availability' => 'not_for_sale',
            'price' => '0',
            'prints' => [['id' => null, 'label' => 'A4', 'price' => '0.00', 'stock' => '']],
        ]))
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => array_keys($errors) === ['prints.0.price']
                && $errors['prints.0.price'][0] === 'Give this print a price above 0.');
        $this->assertSame(0, $piece->refresh()->price_cents);

        // Marked Available, it cannot go on the site at 0.
        $this->saveAs($this->editor, $piece, $this->values($piece, ['availability' => 'available', 'price' => '0']))->assertOk();
        $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $this->version($piece)])
            ->assertStatus(422)
            ->assertJsonPath('errors.price.0', 'Give a price above 0, because the piece is marked Available.');
        $this->assertSame(ListingStatus::Draft, $piece->refresh()->status);

        // On the site, a save that makes it 0 is refused whole.
        $this->saveAs($this->editor, $piece, $this->values($piece, ['price' => '120']))->assertOk();
        $this->actingAs($this->editor)->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $this->version($piece)])->assertOk();
        $this->saveAs($this->editor, $piece, $this->values($piece, ['price' => '$0']))
            ->assertStatus(422)
            ->assertJsonPath('errors.price.0', 'Give a price above 0, because the piece is marked Available.');
        $this->assertSame(12000, $piece->refresh()->price_cents);
    }

    /**
     * The public copies are written after the change is committed. A disk
     * that cannot be written then must not turn a stored publish or save
     * into an error: it is reported, the answer says saved (it was), and
     * photos:reconcile puts the copies right (independent review of 7773a05).
     */
    public function test_a_public_disk_failing_after_commit_does_not_turn_a_stored_change_into_an_error(): void
    {
        $piece = $this->readyPiece();
        $photo = $piece->photographs()->firstOrFail();
        $publicDisk = (string) config('photos.disks.public');
        $root = Storage::disk($publicDisk)->path('');
        $failing = new class($root) extends LocalFilesystemAdapter
        {
            public function write(string $path, string $contents, Config $config): void
            {
                throw UnableToWriteFile::atLocation($path, 'The disk is full.');
            }

            public function writeStream(string $path, $contents, Config $config): void
            {
                throw UnableToWriteFile::atLocation($path, 'The disk is full.');
            }
        };
        Storage::set($publicDisk, new FilesystemAdapter(new Filesystem($failing), $failing, ['root' => $root, 'throw' => true]));
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception::class;
        });

        $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $this->version($piece)])
            ->assertOk()
            ->assertJsonPath('outcome', 'saved')
            ->assertJsonPath('record.status', 'published');
        $this->assertSame(ListingStatus::Published, $piece->refresh()->status);

        $this->saveAs($this->editor, $piece, $this->values($piece, ['summary' => 'Saved while the disk was failing']))
            ->assertOk()
            ->assertJsonPath('outcome', 'saved');
        $this->assertSame('Saved while the disk was failing', $piece->refresh()->summary);
        $this->assertNotSame([], $reported, 'The failure was not reported.');

        // The disk works again: reconcile puts the public copies in place.
        Storage::fake($publicDisk);
        $this->assertSame([], $this->publicFilesOf($photo));
        $this->artisan('photos:reconcile')->assertSuccessful();
        $this->assertCount(3, $this->publicFilesOf($photo));
    }

    /**
     * "Put on the site" whose answer was lost is sent again by the editor
     * exactly as it was, with the same id: it is answered as done, once,
     * rather than refused because the version has moved on.
     */
    public function test_put_on_the_site_sent_again_with_the_same_id_is_answered_as_done_once(): void
    {
        $piece = $this->readyPiece();
        $version = $this->version($piece);
        $id = (string) Str::uuid();
        $publish = fn (?string $saveId) => $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $version, 'save_id' => $saveId]);

        $publish($id)->assertOk()->assertJsonPath('record.status', 'published');
        $publish(strtoupper($id))
            ->assertOk()
            ->assertJsonPath('outcome', 'saved')
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('record.lock_version', $version + 1);

        $this->assertSame($version + 1, $this->version($piece));
        $this->assertSame(1, $this->activityCount(ActivityAction::Published));

        // Another request on the old version is still told it moved on.
        $publish((string) Str::uuid())->assertStatus(409);
        $publish(null)->assertStatus(409);
    }

    public function test_a_piece_in_the_trash_cannot_be_opened_or_saved_and_comes_back_as_it_was(): void
    {
        $piece = $this->readyPiece();
        $piece->publish();
        $photo = $piece->photographs()->firstOrFail();

        $this->actingAs($this->editor)
            ->delete("/studio/artwork/{$piece->id}")
            ->assertRedirect('/studio/artwork');
        $this->assertSoftDeleted($piece);
        $this->assertSame([], $this->publicFilesOf($photo));
        $this->assertSame(1, $this->activityCount(ActivityAction::Trashed));

        $this->get("/studio/artwork/{$piece->id}/edit")->assertNotFound();
        $this->putJson("/studio/artwork/{$piece->id}", ['save_id' => (string) Str::uuid(), 'lock_version' => 0, 'values' => []])->assertNotFound();

        $this->from('/studio/artwork?state=trash')
            ->post("/studio/artwork/{$piece->id}/restore")
            ->assertRedirect('/studio/artwork?state=trash');
        $piece->refresh();
        $this->assertFalse($piece->trashed());
        $this->assertSame(ListingStatus::Published, $piece->status);
        $this->assertNotSame([], $this->publicFilesOf($photo));
        $this->assertSame(1, $this->activityCount(ActivityAction::Restored));

        // Restoring one that is not in the trash changes nothing.
        $this->post("/studio/artwork/{$piece->id}/restore")->assertRedirect();
        $this->assertSame(1, $this->activityCount(ActivityAction::Restored));
    }

    public function test_only_people_who_manage_artwork_can_save_and_nothing_changes_otherwise(): void
    {
        $piece = Artwork::factory()->create(['title' => 'Kept']);
        $before = $this->row($piece);
        $noRole = User::factory()->create();

        $this->saveAs($noRole, $piece, $this->values($piece, ['title' => 'X']))->assertForbidden();
        foreach (['publish', 'unpublish', 'archive', 'discard'] as $action) {
            $this->postJson("/studio/artwork/{$piece->id}/{$action}", ['lock_version' => 0])->assertForbidden();
        }
        $this->delete("/studio/artwork/{$piece->id}")->assertForbidden();

        $this->assertSame($before, $this->row($piece));

        foreach ([User::factory()->owner()->create(), User::factory()->administrator()->create(), $this->editor] as $allowed) {
            $this->saveAs($allowed, $piece, $this->values($piece, ['title' => "By {$allowed->id}"]))->assertOk();
        }
    }

    public function test_there_is_no_way_to_delete_a_piece_for_good(): void
    {
        $piece = Artwork::factory()->trashed()->create();

        $this->actingAs($this->editor)->delete("/studio/artwork/{$piece->id}")->assertNotFound();
        $this->assertNotNull(Artwork::withTrashed()->find($piece->id));
    }

    // How a piece is offered (Phase 5, D-178) ----------------------------------

    public function test_how_a_piece_is_offered_is_one_of_two_choices_and_is_saved(): void
    {
        $piece = $this->readyPiece();

        $this->actingAs($this->editor)->get("/studio/artwork/{$piece->id}/edit")->assertInertia(fn (Assert $inertia) => $inertia
            ->where('piece.values.sales_method', 'fixed_price')
            ->where('options.salesMethods', [
                ['value' => 'fixed_price', 'label' => 'For sale at a set price'],
                ['value' => 'display_only', 'label' => 'Shown only'],
            ]));

        $this->saveAs($this->editor, $piece, $this->values($piece, ['sales_method' => 'display_only']))
            ->assertOk()
            ->assertJsonPath('record.values.sales_method', 'display_only');
        $this->assertSame('display_only', $this->row($piece)['sales_method']);

        // Anything else is refused, and the stored choice stays.
        $this->saveAs($this->editor, $piece, $this->values($piece, ['sales_method' => 'auction']))
            ->assertJsonPath('errors', ['sales_method' => ['Choose whether the original is for sale.']]);
        $this->saveAs($this->editor, $piece, $this->values($piece, ['sales_method' => ['fixed_price']]))
            ->assertJsonPath('errors.sales_method.0', 'Choose whether the original is for sale.');

        $without = $this->values($piece);
        unset($without['sales_method']);
        $this->saveAs($this->editor, $piece, $without)->assertJsonPath('errors.sales_method.0', 'This was missing from the save.');

        $this->assertSame('display_only', $this->row($piece)['sales_method']);
    }

    public function test_a_price_is_needed_only_of_a_piece_for_sale_at_a_set_price_and_available(): void
    {
        // Shown only: on the site without a price, even marked Available.
        $shown = $this->readyPiece();
        $this->saveAs($this->editor, $shown, $this->values($shown, ['sales_method' => 'display_only', 'availability' => 'available', 'price' => '']))->assertOk();
        $this->actingAs($this->editor)->postJson("/studio/artwork/{$shown->id}/publish", ['lock_version' => $this->version($shown)])->assertOk();
        $this->assertSame(ListingStatus::Published, $shown->refresh()->status);

        // On the site, a save is checked as publishing is: changing it to a
        // set price without one is refused, and nothing is changed.
        $this->saveAs($this->editor, $shown, $this->values($shown, ['sales_method' => 'fixed_price']))
            ->assertStatus(422)
            ->assertJsonPath('errors', ['price' => ['Give a price, because the piece is marked Available.']]);
        $this->assertSame('display_only', $this->row($shown)['sales_method']);

        $this->saveAs($this->editor, $shown, $this->values($shown, ['sales_method' => 'fixed_price', 'price' => '0']))
            ->assertStatus(422)
            ->assertJsonPath('errors.price.0', 'Give a price above 0, because the piece is marked Available.');

        $this->saveAs($this->editor, $shown, $this->values($shown, ['sales_method' => 'fixed_price', 'price' => '85']))->assertOk();
        $this->assertSame(['fixed_price', 8500], [$this->row($shown)['sales_method'], $this->row($shown)['price_cents']]);

        // At a set price and not for sale, or sold: no price is needed either.
        foreach (['not_for_sale', 'sold'] as $availability) {
            $this->saveAs($this->editor, $shown, $this->values($shown, ['availability' => $availability, 'price' => '']))->assertOk();
        }

        // A set price, Available, no price: cannot go on the site.
        $unpriced = $this->readyPiece();
        $this->saveAs($this->editor, $unpriced, $this->values($unpriced, ['availability' => 'available', 'price' => '']))->assertOk();
        $this->actingAs($this->editor)->postJson("/studio/artwork/{$unpriced->id}/publish", ['lock_version' => $this->version($unpriced)])
            ->assertStatus(422)
            ->assertJsonPath('errors.price.0', 'Give a price, because the piece is marked Available.');

        // A price she recorded for a piece that is shown only is kept, and still checked as a price.
        $this->saveAs($this->editor, $unpriced, $this->values($unpriced, ['sales_method' => 'display_only', 'price' => 'lots']))
            ->assertJsonPath('errors.price.0', 'The price must be a number, such as 120.');
        $this->saveAs($this->editor, $unpriced, $this->values($unpriced, ['sales_method' => 'display_only', 'price' => '300']))->assertOk();
        $this->assertSame(30000, $this->row($unpriced)['price_cents']);
    }
}
