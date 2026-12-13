<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use App\Site\PublicCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * PublicCatalog filters and counts pieces in SQL by the same rule
 * PhotoPublisher applies to one photograph at a time. This checks the two
 * agree for every combination of the photograph's states, on a piece that
 * is on the site.
 */
class PublicPhotoRuleTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCatalog();
    }

    public function test_the_query_and_the_publisher_agree_on_every_state_of_a_photograph(): void
    {
        $publisher = app(PhotoPublisher::class);
        $checked = 0;

        foreach (PhotoState::cases() as $state) {
            foreach (SizesState::cases() as $sizesState) {
                foreach (['recorded', 'empty', 'none'] as $sizes) {
                    foreach ([false, true] as $removed) {
                        $piece = Artwork::factory()->create(['category_id' => $this->collection('stones')->id]);
                        $photo = $this->photoOf($piece, attributes: [
                            'state' => $state,
                            'sizes_state' => $sizesState,
                            ...match ($sizes) {
                                'recorded' => [],
                                'empty' => ['sizes' => []],
                                'none' => ['sizes' => null],
                            },
                        ]);
                        $piece->publish();

                        if ($removed) {
                            $photo->delete();
                        }

                        $photo = Photograph::withTrashed()->findOrFail($photo->id);
                        $byQuery = PublicCatalog::publicPhotos(Photograph::query())->whereKey($photo->id)->exists();
                        $label = "{$state->value}, sizes {$sizesState->value}, {$sizes}".($removed ? ', removed' : '');

                        $this->assertSame($publisher->shouldBePublic($photo), $byQuery, "The two rules disagree for a photograph that is {$label}.");
                        $this->assertSame($byQuery, app(PublicCatalog::class)->pieces()->whereKey($piece->id)->exists(), "The piece's visibility is wrong when its photograph is {$label}.");
                        $checked++;
                    }
                }
            }
        }

        $this->assertSame(count(PhotoState::cases()) * count(SizesState::cases()) * 6, $checked);
    }
}
