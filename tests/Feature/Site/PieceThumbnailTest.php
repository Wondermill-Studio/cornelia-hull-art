<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use App\Site\PieceMedia;
use App\Site\PublicCatalog;
use App\Site\PublicPresenter;
use App\Site\Views\PieceCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Photos\AuthorsThumbnails;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * Which pictures of a piece with an authored thumbnail are shown where:
 * every row of the table in docs/plans/thumbnail-authoring.md, section 4,
 * through App\Site\PieceMedia and what PublicPresenter gives a gallery
 * tile, the artwork page and the share image. P is the piece's public
 * photographs (Front, View 2, View 3), K the thumbnail's source, T the
 * thumbnail.
 */
class PieceThumbnailTest extends TestCase
{
    use AuthorsThumbnails;
    use MakesPublicPieces;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCatalog();
    }

    private function photo(Artwork $piece, string $label): Photograph
    {
        return $piece->photographs()->where('label', $label)->firstOrFail();
    }

    private function loaded(Artwork $piece): Artwork
    {
        $loaded = app(PublicCatalog::class)->piece((string) $piece->slug);
        $this->assertNotNull($loaded);

        return $loaded;
    }

    /**
     * What a visitor is given of the piece: the tile's first picture
     * ("T" for the authored thumbnail), the tile's others, the artwork
     * page's views and the share image, each by its photograph's label.
     *
     * @return array{tile: list<string>, page: list<string>, share: string|null}
     */
    private function shown(Artwork $piece): array
    {
        $piece = $this->loaded($piece);
        $presenter = app(PublicPresenter::class);
        $card = $presenter->card($piece, photos: true);
        $this->assertInstanceOf(PieceCard::class, $card);

        $labelOf = [];

        foreach (Photograph::withTrashed()->where('artwork_id', $piece->id)->get() as $photo) {
            foreach (array_keys((array) $photo->sizes) as $size) {
                $labelOf['/storage/photos/'.$photo->public_token.'/'.$size.'.webp'] = (string) $photo->label;
            }
        }

        $name = fn (string $url): string => $labelOf[(string) parse_url($url, PHP_URL_PATH)] ?? 'T';
        $share = $presenter->shareImage($piece);

        // The card's picture is the one every other list is given.
        $this->assertEquals($card->image, $presenter->thumbnail($piece));

        return [
            'tile' => [$card->image->authored ? 'T' : $name($card->image->src), ...array_map(fn ($photo) => $name($photo->src), $card->photos ?? [])],
            'page' => array_map(fn ($view) => $name($view->src), $presenter->detail($piece)->views),
            'share' => $share !== null ? $name($share->url) : null,
        ];
    }

    public function test_no_thumbnail(): void
    {
        $piece = $this->publicPiece(photos: 3);

        $this->assertSame([
            'tile' => ['Front', 'View 2', 'View 3'],
            'page' => ['Front', 'View 2', 'View 3'],
            'share' => 'Front',
        ], $this->shown($piece));
        $this->assertNull(PieceMedia::of($this->loaded($piece))->thumbnail());
    }

    public function test_a_thumbnail_whose_source_is_not_hidden(): void
    {
        $piece = $this->publicPiece(photos: 3);
        $this->recordRender($this->thumbnailOf($piece, $this->photo($piece, 'View 2')));

        $this->assertSame([
            'tile' => ['T', 'Front', 'View 3'],
            'page' => ['Front', 'View 2', 'View 3'],
            'share' => 'Front',
        ], $this->shown($piece));
    }

    public function test_a_thumbnail_whose_source_is_hidden(): void
    {
        $piece = $this->publicPiece(photos: 3);
        $this->recordRender($this->thumbnailOf($piece, $this->photo($piece, 'Front'), attributes: ['hides_source' => true]));

        $this->assertSame([
            'tile' => ['T', 'View 2', 'View 3'],
            'page' => ['View 2', 'View 3'],
            'share' => 'View 2',
        ], $this->shown($piece));
    }

    public function test_a_hidden_source_that_is_the_only_photograph_is_still_shown_on_the_page(): void
    {
        $piece = $this->publicPiece(photos: 1);
        $this->recordRender($this->thumbnailOf($piece, $this->photo($piece, 'Front'), attributes: ['hides_source' => true]));

        $this->assertSame(['tile' => ['T'], 'page' => ['Front'], 'share' => 'Front'], $this->shown($piece));

        // And before the thumbnail is made, the piece is still there.
        $piece->thumbnail()->update(['rendered' => null, 'render_state' => 'pending']);
        $this->assertSame(['tile' => ['Front'], 'page' => ['Front'], 'share' => 'Front'], $this->shown($piece));
        $this->get('/gallery')->assertInertia(fn (Assert $page) => $page->has('pieces', 1));
    }

    public function test_a_thumbnail_not_made_yet_hides_its_source_already(): void
    {
        $piece = $this->publicPiece(photos: 3);
        $this->thumbnailOf($piece, $this->photo($piece, 'Front'), attributes: ['hides_source' => true]);

        $this->assertSame([
            'tile' => ['View 2', 'View 3'],
            'page' => ['View 2', 'View 3'],
            'share' => 'View 2',
        ], $this->shown($piece));

        // Not hidden and not made yet: exactly as without one.
        $piece->thumbnail()->update(['hides_source' => false]);
        $this->assertSame(['Front', 'View 2', 'View 3'], $this->shown($piece)['tile']);
    }

    public function test_a_thumbnail_whose_source_is_removed_staged_or_not_ready_is_dormant(): void
    {
        foreach (['removed', 'staged', 'pending'] as $case) {
            $piece = $this->publicPiece(['title' => "Dormant {$case}"], photos: 3);
            $source = $this->photo($piece, 'View 2');
            $this->recordRender($this->thumbnailOf($piece, $source, attributes: ['hides_source' => true]));

            match ($case) {
                'removed' => $source->delete(),
                'staged' => $source->forceFill(['state' => PhotoState::Staged])->save(),
                'pending' => $source->forceFill(['sizes_state' => 'pending', 'sizes' => null])->save(),
            };

            $this->assertSame([
                'tile' => ['Front', 'View 3'],
                'page' => ['Front', 'View 3'],
                'share' => 'Front',
            ], $this->shown($piece), $case);
            $this->assertNull(PieceMedia::of($this->loaded($piece))->thumbnail(), $case);
        }
    }

    public function test_a_new_crop_waiting_keeps_the_earlier_thumbnail_and_a_new_source_keeps_it_only_while_the_earlier_source_is_public(): void
    {
        $piece = $this->publicPiece(photos: 3);
        $front = $this->photo($piece, 'Front');
        $thumbnail = $this->recordRender($this->thumbnailOf($piece, $front));

        // A new crop: the files are of the earlier one, and still shown.
        $this->thumbnailOf($piece, $front, ['x' => 0.0, 'y' => 0.0, 'width' => 0.4, 'height' => 0.4]);
        $this->assertFalse($thumbnail->refresh()->isCurrent());
        $this->assertSame(['T', 'View 2', 'View 3'], $this->shown($piece)['tile']);

        // Moved to another photograph: the earlier files serve while the
        // photograph they were cut from is public; never both T and K.
        $this->thumbnailOf($piece, $this->photo($piece, 'View 2'));
        $this->assertSame(['T', 'Front', 'View 3'], $this->shown($piece)['tile']);

        // That photograph removed: its crop is no longer shown anywhere.
        $front->delete();
        $this->assertSame(['View 2', 'View 3'], $this->shown($piece)['tile']);
        $this->assertNull(PieceMedia::of($this->loaded($piece))->thumbnail());
    }

    public function test_the_authored_picture_has_its_true_size_its_mask_and_the_words_of_its_source(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron'], photos: 2);
        $source = $this->photo($piece, 'View 2');
        $source->forceFill(['alt_text' => 'A heron painted on a grey stone'])->save();
        $thumbnail = $this->recordRender($this->thumbnailOf($piece, $source, attributes: ['mask' => ['type' => 'ellipse']]));

        $image = (array) app(PublicPresenter::class)->thumbnail($this->loaded($piece))?->toArray();
        $base = '/storage/photos/'.$thumbnail->public_token;

        $this->assertSame(['src', 'srcSet', 'width', 'height', 'alt', 'authored', 'mask'], array_keys($image));
        $this->assertStringEndsWith("{$base}/medium.webp", $image['src']);
        $this->assertSame(3, substr_count($image['srcSet'], $base));
        $this->assertStringContainsString('small.webp 320w', $image['srcSet']);
        $this->assertStringContainsString('large.webp 960w', $image['srcSet']);
        $this->assertSame([960, 720], [$image['width'], $image['height']]);
        $this->assertSame('A heron painted on a grey stone', $image['alt']);
        $this->assertTrue($image['authored']);
        $this->assertSame(['type' => 'ellipse'], $image['mask']);

        // A mask this version does not know is not sent.
        $thumbnail->forceFill(['mask' => ['type' => 'from-the-future']])->save();
        $this->assertArrayNotHasKey('mask', (array) app(PublicPresenter::class)->thumbnail($this->loaded($piece))?->toArray());
    }

    public function test_a_piece_without_a_thumbnail_is_given_exactly_what_it_was_before(): void
    {
        $piece = $this->publicPiece(['title' => 'As before'], photos: 2);
        $this->photoOf($piece, 1000, 1500, ['label' => 'Tall', 'position' => 0]);
        $piece = $this->loaded($piece);

        $card = (array) app(PublicPresenter::class)->card($piece, photos: true)?->toArray();

        $this->assertSame(['slug', 'href', 'title', 'image', 'photos'], array_values(array_diff(array_keys($card), ['medium', 'year', 'summary', 'original', 'print'])));
        $this->assertSame(['src', 'srcSet', 'width', 'height', 'alt', 'fullSrc'], array_keys($card['image']));
        // The first photograph, whole, at its own proportions.
        $this->assertSame(['Tall'], $this->labelsOf([$card['image']]));
        $this->assertSame([1000, 1500], [$card['image']['width'], $card['image']['height']]);
        $this->assertSame(['src', 'srcSet', 'width', 'height', 'alt'], array_keys($card['photos'][0]));
        $this->assertCount(2, $card['photos']);
    }

    public function test_every_list_shows_the_thumbnail_and_the_artwork_page_never_does(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron', 'is_featured' => true, 'sort_order' => 1], photos: 2);
        $other = $this->publicPiece(['title' => 'Otter'], photos: 1);
        $thumbnail = $this->recordRender($this->thumbnailOf($piece, $this->photo($piece, 'Front'), attributes: ['mask' => ['type' => 'ellipse'], 'hides_source' => true]));
        $token = $thumbnail->public_token;

        $this->get('/gallery')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('pieces', function ($pieces) use ($token): bool {
                $heron = collect($pieces)->firstWhere('title', 'Heron');
                $this->assertStringContainsString($token, $heron['image']['src']);
                $this->assertTrue($heron['image']['authored']);
                $this->assertSame(['type' => 'ellipse'], $heron['image']['mask']);
                $this->assertSame(['View 2'], $this->labelsOf($heron['photos']));
                $this->assertArrayNotHasKey('authored', collect($pieces)->firstWhere('title', 'Otter')['image']);

                return true;
            })
        );

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            // The small picture a visitor chooses the piece by is the thumbnail;
            // the picture shown large is a whole photograph, and not the one she left out.
            ->where('featured.pieces.0.image.authored', true)
            ->missing('featured.pieces.0.picture.authored')
            ->where('featured.pieces.0.picture', fn ($picture) => $this->labelsOf([collect($picture)->all()]) === ['View 2'])
            ->where('collections.0.image.authored', true)
            ->where('collections.0.image.mask.type', 'ellipse')
        );

        $this->get("/artwork/{$other->slug}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('related', function ($related) use ($token): bool {
                $this->assertStringContainsString($token, collect($related['pieces'] ?? $related)->firstWhere('title', 'Heron')['image']['src']);

                return true;
            })
        );

        $response = $this->get("/artwork/{$piece->slug}")->assertOk();
        $this->assertStringNotContainsString($token, (string) $response->getContent());
        $response->assertInertia(fn (Assert $page) => $page
            ->has('piece.views', 1)
            ->where('piece.views.0', fn ($view) => $this->labelsOf([collect($view)->all()]) === ['View 2'])
            ->missing('piece.views.0.authored')
        );
    }

    public function test_a_thumbnail_is_never_given_an_address_when_it_must_not_be_public(): void
    {
        $presenter = app(PublicPresenter::class);
        $piece = $this->publicPiece(photos: 2);
        $thumbnail = $this->recordRender($this->thumbnailOf($piece, $this->photo($piece, 'Front')));
        $with = fn (): Artwork => Artwork::withTrashed()->with(['photographs', 'thumbnail', 'printOptions'])->findOrFail($piece->id);

        $this->assertTrue($presenter->card($with())?->image->authored);

        $piece->unpublish();
        $this->assertNull($presenter->card($with()));
        $this->assertNull($presenter->thumbnail($with()));
        $this->assertFalse(app(PhotoPublisher::class)->thumbnailShouldBePublic($thumbnail->refresh()));

        $piece->publish();
        $this->assertTrue($presenter->card($with())?->image->authored);

        $piece->delete();
        $this->assertNull($presenter->thumbnail($with()));
    }
}
