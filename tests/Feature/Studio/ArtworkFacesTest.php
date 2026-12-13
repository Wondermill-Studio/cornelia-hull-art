<?php

namespace Tests\Feature\Studio;

use App\Enums\PhotoFace;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Photograph;
use App\Models\User;
use App\Saving\ArtworkForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The front and the reverse of a piece, for the home page's "Turn it
 * over" (D-297), as the artwork editor saves them: with each photograph of
 * the list, and kept only as a pair. One side without the other is not
 * saved; removing either photograph leaves the piece with neither.
 */
class ArtworkFacesTest extends TestCase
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
     * A draft with three prepared, described photographs.
     *
     * @return array{0: Artwork, 1: Photograph, 2: Photograph, 3: Photograph}
     */
    private function piece(): array
    {
        $piece = Artwork::factory()->create(['title' => 'Heron stone']);
        $photos = [];

        foreach (range(1, 3) as $number) {
            $photo = $this->upload($this->editor, $piece);
            $photo->forceFill(['alt_text' => "View {$number} of the stone"])->save();
            $photos[] = $photo;
        }

        return [$piece->refresh(), ...$photos];
    }

    /**
     * @return array<string, mixed>
     */
    private function item(Photograph $photo, ?string $face, ?int $replaces = null): array
    {
        return ['id' => $photo->id, 'label' => '', 'caption' => '', 'face' => $face, 'alt_text' => 'A view of the stone', 'replaces' => $replaces];
    }

    /**
     * Saves the piece with these photographs listed, as the editor does.
     *
     * @param  list<array<string, mixed>>  $photos
     * @param  list<int>  $removed
     * @return TestResponse<Response>
     */
    private function save(Artwork $piece, array $photos, array $removed = []): TestResponse
    {
        $stored = Artwork::withTrashed()->findOrFail($piece->id);

        return $this->actingAs($this->editor)->putJson("/studio/artwork/{$piece->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => (int) $stored->lock_version,
            'values' => [...app(ArtworkForm::class)->values($stored), 'photos' => $photos, 'removed_photos' => $removed],
        ]);
    }

    /**
     * @return list<string|null>
     */
    private function faces(Photograph ...$photos): array
    {
        return array_map(fn (Photograph $photo) => $photo->refresh()->face?->value, $photos);
    }

    public function test_a_front_and_a_reverse_are_saved_together_and_given_back_to_the_editor(): void
    {
        [$piece, $a, $b, $c] = $this->piece();

        $this->save($piece, [$this->item($a, 'front'), $this->item($b, null), $this->item($c, 'reverse')])
            ->assertOk()
            ->assertJsonPath('record.values.photos.0.face', 'front')
            ->assertJsonPath('record.values.photos.1.face', null)
            ->assertJsonPath('record.values.photos.2.face', 'reverse')
            ->assertJsonPath('record.photo_details.photos.2.face', 'reverse')
            // A draft: chosen, but the home page shows only what is on the site.
            ->assertJsonPath('record.turn_it_over', ['chosen' => true, 'on_home_page' => false, 'pieces' => 0]);

        $this->assertSame(['front', null, 'reverse'], $this->faces($a, $b, $c));

        // The sides move with her choice: the pair is swapped, then moved.
        $this->save($piece, [$this->item($a, 'reverse'), $this->item($b, 'front'), $this->item($c, null)])->assertOk();
        $this->assertSame(['reverse', 'front', null], $this->faces($a, $b, $c));

        // Reordering changes no side.
        $this->save($piece, [$this->item($b, 'front'), $this->item($c, null), $this->item($a, 'reverse')])
            ->assertOk()
            ->assertJsonPath('record.values.photos.0.id', $b->id);
        $this->assertSame(['reverse', 'front', null], $this->faces($a, $b, $c));

        $this->actingAs($this->editor)->get("/studio/artwork/{$piece->id}/edit")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('piece.values.photos.0.face', 'front')
                ->where('piece.values.photos.2.face', 'reverse')
                ->where('piece.turn_it_over.chosen', true));
    }

    public function test_one_side_without_the_other_is_not_saved(): void
    {
        [$piece, $a, $b, $c] = $this->piece();

        foreach (['front', 'reverse'] as $lone) {
            $this->save($piece, [$this->item($a, $lone), $this->item($b, null), $this->item($c, null)])
                ->assertOk()
                ->assertJsonPath('record.values.photos.0.face', null)
                ->assertJsonPath('record.turn_it_over.chosen', false);
            $this->assertSame([null, null, null], $this->faces($a, $b, $c));
        }

        // A pair, then one of its sides cleared: neither is kept.
        $this->save($piece, [$this->item($a, 'front'), $this->item($b, 'reverse'), $this->item($c, null)])->assertOk();
        $this->assertSame(['front', 'reverse', null], $this->faces($a, $b, $c));

        $this->save($piece, [$this->item($a, 'front'), $this->item($b, null), $this->item($c, null)])
            ->assertOk()
            ->assertJsonPath('record.values.photos.0.face', null);
        $this->assertSame([null, null, null], $this->faces($a, $b, $c));

        // Nor two fronts, nor both sides on one photograph's place in the list.
        $this->save($piece, [$this->item($a, 'front'), $this->item($b, 'front'), $this->item($c, 'reverse')])->assertOk();
        $this->assertSame([null, null, null], $this->faces($a, $b, $c));
    }

    public function test_removing_a_side_leaves_the_piece_with_neither_and_restoring_does_not_bring_it_back(): void
    {
        [$piece, $a, $b, $c] = $this->piece();
        $this->save($piece, [$this->item($a, 'front'), $this->item($b, 'reverse'), $this->item($c, null)])->assertOk();

        // The editor clears the pair when she removes a side; even if a
        // page did not, the server keeps no side alone.
        $this->save($piece, [$this->item($a, 'front'), $this->item($c, null)], removed: [$b->id])
            ->assertOk()
            ->assertJsonPath('record.turn_it_over.chosen', false);
        $this->assertTrue($b->refresh()->trashed());
        $this->assertSame([null, null, null], $this->faces($a, $b, $c));

        $this->save($piece, [$this->item($a, null), $this->item($c, null), $this->item($b, null)])->assertOk();
        $this->assertFalse($b->refresh()->trashed());
        $this->assertSame([null, null, null], $this->faces($a, $b, $c));
    }

    public function test_a_replacement_takes_the_side_of_the_photograph_it_replaces(): void
    {
        [$piece, $a, $b] = $this->piece();
        $this->save($piece, [$this->item($a, 'front'), $this->item($b, 'reverse')])->assertOk();
        $new = $this->upload($this->editor, $piece->refresh());

        // As the editor sends it: the new photograph in the old one's
        // place, with its words and its side.
        $this->save($piece, [$this->item($a, 'front'), $this->item($new, 'reverse', replaces: $b->id)])
            ->assertOk()
            ->assertJsonPath('record.values.photos.1.id', $new->id)
            ->assertJsonPath('record.values.photos.1.face', 'reverse');

        $this->assertTrue($b->refresh()->trashed());
        $this->assertSame(['front', null, 'reverse'], $this->faces($a, $b, $new));
    }

    public function test_a_list_that_does_not_send_sides_changes_none(): void
    {
        [$piece, $a, $b, $c] = $this->piece();
        $this->save($piece, [$this->item($a, 'front'), $this->item($b, 'reverse'), $this->item($c, null)])->assertOk();

        // A page from before the field, or a series' list.
        $without = fn (Photograph $photo): array => ['id' => $photo->id, 'label' => 'kept', 'alt_text' => 'A view of the stone', 'replaces' => null];

        $this->save($piece, [$without($c), $without($a), $without($b)])->assertOk();

        $this->assertSame(['front', 'reverse', null], $this->faces($a, $b, $c));
        $this->assertSame('kept', $a->refresh()->label);
    }

    public function test_a_side_that_is_neither_front_nor_reverse_is_refused(): void
    {
        [$piece, $a, $b] = $this->piece();

        $this->save($piece, [$this->item($a, 'back'), $this->item($b, 'reverse')])
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => ($errors['photos.0.face'][0] ?? null) === 'The front and reverse could not be read. Reload the page.');
        $this->assertSame([null, null], $this->faces($a, $b));
    }

    public function test_the_editor_and_the_list_say_whether_the_home_page_chooses_from_the_piece(): void
    {
        [$piece, $a, $b] = $this->piece();
        $this->save($piece, [$this->item($a, 'front'), $this->item($b, 'reverse')])->assertOk();

        $this->actingAs($this->editor)->get('/studio/artwork')->assertInertia(fn (Assert $page) => $page
            ->where('pieces.0.turnItOver', true));

        // On the site, it is one of the pieces the home page chooses from.
        $piece->refresh()->forceFill(['category_id' => Category::factory()->create()->id])->save();
        $piece->refresh()->publish();

        $this->actingAs($this->editor)->get("/studio/artwork/{$piece->id}/edit")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('piece.turn_it_over', ['chosen' => true, 'on_home_page' => true, 'pieces' => 1]));

        // A piece without the pair says so in the list.
        $other = Artwork::factory()->create(['title' => 'Plain']);
        $this->upload($this->editor, $other)->forceFill(['face' => PhotoFace::Front])->save();

        $this->actingAs($this->editor)->get('/studio/artwork?search=Plain')->assertInertia(fn (Assert $page) => $page
            ->where('pieces.0.title', 'Plain')
            ->where('pieces.0.turnItOver', false));
    }
}
