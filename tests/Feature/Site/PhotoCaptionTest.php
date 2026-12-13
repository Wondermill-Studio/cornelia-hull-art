<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoFace;
use App\Models\Artwork;
use App\Models\Series;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\Shop\MakesSeries;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * A photograph's working label and its public caption (D-241, AU-17).
 *
 * The label is hers: a word to tell her photographs apart in the studio
 * ("crop", "retake", "alternate view"). The caption is optional and is the
 * only words of a photograph's that a visitor is shown beside it. These
 * tests hold the public side of that: no public page is sent a label, in
 * its properties or anywhere in its response, and a caption is sent only
 * for a photograph that has one.
 */
class PhotoCaptionTest extends TestCase
{
    use MakesPublicPieces;
    use MakesSeries;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    /** A word no page of the site says, so that finding it means a label got out. */
    private const WORKING_WORD = 'zzworkword';

    private const CAPTION = 'Signed on the back';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
    }

    /**
     * A featured piece on the site with three photographs: the first
     * described but without a caption, chosen as its front; the second
     * chosen as its reverse, with a caption and no description; the third
     * with neither.
     */
    private function piece(): Artwork
    {
        $piece = Artwork::factory()->create([
            'category_id' => $this->collection('stones')->id, 'title' => 'Heron stone', 'is_featured' => true,
        ]);
        $this->photoOf($piece, attributes: ['label' => self::WORKING_WORD.' crop', 'alt_text' => 'A heron painted on a grey stone', 'face' => PhotoFace::Front]);
        $this->photoOf($piece, attributes: ['label' => self::WORKING_WORD.' back', 'alt_text' => null, 'caption' => self::CAPTION, 'face' => PhotoFace::Reverse]);
        $this->photoOf($piece, attributes: ['label' => self::WORKING_WORD.' spare', 'alt_text' => null]);
        $piece->publish();

        return $piece->refresh();
    }

    /** A series on the site with two photographs, the second with a caption. */
    private function series(): Series
    {
        $series = $this->publicSeries(photos: 0, publish: false);
        $this->seriesPhoto($series, self::WORKING_WORD.' pig', ['alt_text' => 'A felted pig']);
        $this->seriesPhoto($series, self::WORKING_WORD.' pair retake', ['alt_text' => 'A felted pig and sheep', 'caption' => 'The pig and the sheep together']);
        $series->publish();

        return $series->refresh();
    }

    /**
     * Every picture in a page's properties: each array that has an address.
     *
     * @return list<array<string, mixed>>
     */
    private static function pictures(mixed $props): array
    {
        if (! is_array($props)) {
            return [];
        }

        $found = isset($props['src']) && is_string($props['src']) ? [$props] : [];

        foreach ($props as $value) {
            $found = [...$found, ...self::pictures($value)];
        }

        return $found;
    }

    /**
     * @return array<string, mixed>
     */
    private function propsOf(string $url): array
    {
        $response = $this->get($url)->assertOk();

        // Nowhere in what is sent: the properties, the page's description,
        // the picture a link is previewed with.
        $sent = $response->getContent()."\n".json_encode($response->viewData('page'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsStringIgnoringCase(self::WORKING_WORD, $sent, "{$url} was sent a working label");

        return $response->viewData('page')['props'];
    }

    public function test_no_public_page_is_sent_a_photographs_working_label(): void
    {
        $piece = $this->piece();
        $other = $this->publicPiece(['title' => 'Otter stone']);
        $series = $this->series();

        $pages = [
            '/', '/gallery', "/artwork/{$piece->slug}", "/artwork/{$other->slug}",
            '/made-to-order', "/made-to-order/{$series->slug}",
        ];

        foreach ($pages as $url) {
            $props = $this->propsOf($url);
            // "Turn it over" names its two faces itself: see the test below.
            unset($props['turnItOver']);
            $pictures = self::pictures($props);

            $this->assertNotSame([], $pictures, "{$url} shows no picture: the test would prove nothing");

            foreach ($pictures as $picture) {
                $this->assertArrayNotHasKey('label', $picture, "a picture on {$url} carries a label");
            }
        }
    }

    public function test_the_cart_and_what_search_engines_read_are_not_sent_a_label_either(): void
    {
        $this->openTheShop();
        $piece = $this->piece();
        $piece->forceFill(['availability' => 'available', 'price_cents' => 12000])->save();
        $series = $this->series();

        // The cart, with the piece and a made-to-order line in it: each
        // line is pictured.
        $this->addOriginal($piece)->assertRedirect();
        $this->post('/cart/items', ['series' => $series->slug])->assertRedirect();
        $lines = $this->propsOf('/cart')['lines'];
        $this->assertCount(2, $lines);
        $this->assertCount(2, self::pictures($lines), 'Each line of the cart is pictured: the test would prove nothing otherwise');

        // The sitemap and robots.txt are not pages of the application.
        foreach (['/sitemap.xml', '/robots.txt'] as $url) {
            $response = $this->get($url)->assertOk();
            $sent = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
            $this->assertStringNotContainsStringIgnoringCase(self::WORKING_WORD, $sent, "{$url} was sent a working label");
        }
    }

    public function test_a_caption_is_sent_only_for_a_photograph_that_has_one(): void
    {
        $piece = $this->piece();
        $series = $this->series();

        $this->get("/artwork/{$piece->slug}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('piece.views', 3)
            ->missing('piece.views.0.caption')
            ->where('piece.views.1.caption', self::CAPTION)
            ->missing('piece.views.2.caption')
        );

        $tile = collect($this->propsOf('/gallery')['pieces'])->firstWhere('title', 'Heron stone');
        $this->assertArrayNotHasKey('caption', $tile['image']);
        $this->assertSame([self::CAPTION, null], array_map(fn (array $photo) => $photo['caption'] ?? null, $tile['photos']));

        $views = $this->propsOf("/made-to-order/{$series->slug}")['series']['views'];
        $this->assertSame([null, 'The pig and the sheep together'], array_map(fn (array $view) => $view['caption'] ?? null, $views));

        $card = collect($this->propsOf('/made-to-order')['series'])->firstWhere('title', $series->title);
        $this->assertArrayNotHasKey('caption', $card['image']);
        $this->assertSame(['The pig and the sheep together'], array_column($card['photos'], 'caption'));
    }

    public function test_a_picture_is_described_by_her_description_then_her_caption_and_never_by_her_label(): void
    {
        $piece = $this->piece();

        $this->get("/artwork/{$piece->slug}")->assertOk()->assertInertia(fn (Assert $page) => $page
            // Her description, as she wrote it.
            ->where('piece.views.0.alt', 'A heron painted on a grey stone')
            // None: the piece's title and the caption she wrote for visitors.
            ->where('piece.views.1.alt', 'Heron stone, '.self::CAPTION)
            // Neither: the title alone. The label is not put in their place.
            ->where('piece.views.2.alt', 'Heron stone')
        );
    }

    public function test_turn_it_over_shows_the_sides_she_chose_and_names_them_in_the_sites_words(): void
    {
        $piece = $this->piece();

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('turnItOver.title', 'Heron stone')
            // The photograph she chose as the front, whatever she called
            // it: named "Front", not by her word.
            ->where('turnItOver.front.label', 'Front')
            ->where('turnItOver.front.alt', 'A heron painted on a grey stone')
            // The one she chose as the reverse is named "Reverse" and
            // carries her caption.
            ->where('turnItOver.reverse.label', 'Reverse')
            ->where('turnItOver.reverse.caption', self::CAPTION)
            ->where('turnItOver.reverse', fn ($reverse) => $this->labelsOf([collect($reverse)->all()]) === [self::WORKING_WORD.' back'])
        );

        // Neither a label nor a caption makes a reverse: only her choice does.
        $piece->photographs()->where('face', PhotoFace::Reverse)->update(['face' => null, 'label' => 'Reverse', 'caption' => 'Reverse']);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->where('turnItOver', null));
    }
}
