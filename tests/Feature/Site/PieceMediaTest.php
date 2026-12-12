<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoState;
use App\Models\Photograph;
use App\Site\PieceMedia;
use App\Site\PublicCatalog;
use App\Site\PublicPresenter;
use App\Site\Views\TilePhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * Which photographs of a piece are shown where (App\Site\PieceMedia), and
 * what a gallery tile is given of them (PublicPresenter::card()): the
 * first as its picture, the others for cycling through, and nothing that
 * is not public.
 */
class PieceMediaTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCatalog();
    }

    /**
     * @param  list<Photograph>  $photos
     * @return list<string|null>
     */
    private static function labels(array $photos): array
    {
        return array_map(fn (Photograph $photo): ?string => $photo->label, $photos);
    }

    public function test_every_sequence_is_the_public_photographs_in_her_order(): void
    {
        $piece = $this->publicPiece(['title' => 'Three sides'], photos: 3);
        // Her order is `position`, not the order they were added in.
        $piece->photographs()->where('label', 'View 3')->update(['position' => 0]);

        $media = PieceMedia::of(app(PublicCatalog::class)->piece((string) $piece->slug));

        $this->assertSame(['View 3', 'Front', 'View 2'], self::labels($media->viewer()));
        $this->assertSame('View 3', $media->cover()?->label);
        $this->assertSame(['View 3', 'Front', 'View 2'], self::labels($media->tile()));
        $this->assertSame($media->cover(), $media->tile()[0], 'the tile starts with the cover');
    }

    public function test_a_photograph_that_is_not_public_is_in_no_sequence_even_when_it_was_loaded(): void
    {
        $piece = $this->publicPiece(['title' => 'Mixed'], photos: 2);
        $this->photoOf($piece, attributes: ['label' => 'Staged', 'state' => PhotoState::Staged]);
        $this->photoOf($piece, attributes: ['label' => 'Pending', 'sizes_state' => 'pending', 'sizes' => null]);
        $this->photoOf($piece, attributes: ['label' => 'Sizeless', 'sizes' => ['thumbnail' => ['width' => 0, 'height' => 0, 'bytes' => 0]]]);
        $this->photoOf($piece, attributes: ['label' => 'Removed'])->delete();

        // Every photograph of the piece, as no public read would load them.
        $piece = $piece->fresh()->setRelation('photographs', Photograph::withTrashed()->where('artwork_id', $piece->id)->orderBy('position')->get());
        $this->assertCount(6, $piece->photographs);

        $media = PieceMedia::of($piece);

        $this->assertSame(['Front', 'View 2'], self::labels($media->viewer()));
        $this->assertSame(['Front', 'View 2'], self::labels($media->tile()));
    }

    public function test_a_piece_without_a_public_photograph_has_no_cover_and_an_empty_tile(): void
    {
        $piece = $this->publicPiece(['title' => 'Bare']);
        $piece->photographs()->update(['state' => PhotoState::Staged]);

        $media = PieceMedia::of($piece->fresh());

        $this->assertNull($media->cover());
        $this->assertSame([], $media->viewer());
        $this->assertSame([], $media->tile());
        $this->assertNull(app(PublicPresenter::class)->card($piece->fresh(), photos: true));
    }

    public function test_a_card_carries_its_other_photographs_only_when_asked_and_only_when_there_are_some(): void
    {
        $catalog = app(PublicCatalog::class);
        $presenter = app(PublicPresenter::class);
        $one = $catalog->piece((string) $this->publicPiece(['title' => 'One side'])->slug);
        $three = $this->publicPiece(['title' => 'Three sides'], photos: 3);
        $three->photographs()->where('label', 'View 2')->update(['alt_text' => null]);
        $three->photographs()->where('label', 'View 3')->update(['alt_text' => 'Seen from above', 'label' => null]);
        $three = $catalog->piece((string) $three->slug);

        $this->assertNull($presenter->card($three)?->photos, 'not unless the list asks');
        $this->assertNull($presenter->card($one, photos: true)?->photos);
        $this->assertArrayNotHasKey('photos', (array) $presenter->card($one, photos: true)?->toArray());

        $card = $presenter->card($three, photos: true);
        $this->assertNotNull($card);
        $this->assertSame(['Front'], $this->labelsOf([$card->image->toArray()]));
        $this->assertContainsOnlyInstancesOf(TilePhoto::class, (array) $card->photos);

        $photos = $card->toArray()['photos'];
        $this->assertCount(2, $photos);
        // Her label for it ("View 2") is not sent, nor used to describe
        // it: with no description it is named by the piece (D-241).
        $this->assertSame(['src', 'srcSet', 'width', 'height', 'alt'], array_keys($photos[0]));
        $this->assertSame('Three sides', $photos[0]['alt']);
        $this->assertSame(['View 2', null], $this->labelsOf($photos));
        // The words she wrote describe it.
        $this->assertSame(['src', 'srcSet', 'width', 'height', 'alt'], array_keys($photos[1]));
        $this->assertSame('Seen from above', $photos[1]['alt']);
        // The same picture is not both the tile's first and one of the others.
        $this->assertNotContains($card->image->src, array_column($photos, 'src'));
        $this->assertCount(3, array_unique([$card->image->src, ...array_column($photos, 'src')]));
    }

    public function test_the_gallery_sends_them_and_the_home_page_and_related_pieces_do_not(): void
    {
        $this->publicPiece(['title' => 'One side']);
        $two = $this->publicPiece(['title' => 'Two sides'], photos: 2);

        $this->get('/gallery')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('pieces', 2)
            ->where('pieces', function ($pieces): bool {
                $bySlug = collect($pieces)->keyBy('title');
                $this->assertArrayNotHasKey('photos', $bySlug['One side']);
                $this->assertCount(1, $bySlug['Two sides']['photos']);
                $this->assertSame(['View 2'], $this->labelsOf($bySlug['Two sides']['photos']));
                $this->assertSame(['Front'], $this->labelsOf([$bySlug['Two sides']['image']]));

                return true;
            })
        );

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('featured.pieces', fn ($pieces): bool => collect($pieces)->every(fn ($piece): bool => ! array_key_exists('photos', $piece)))
        );

        $this->get('/artwork/'.$two->slug)->assertInertia(fn (Assert $page) => $page
            ->has('piece.views', 2)
            ->where('related.pieces', fn ($pieces): bool => collect($pieces)->every(fn ($piece): bool => ! array_key_exists('photos', $piece)))
        );
    }
}
