<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoState;
use App\Enums\ReservationState;
use App\Enums\SettingKey;
use App\Models\Artwork;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Models\Reservation;
use App\Models\Series;
use App\Models\SeriesStyle;
use App\Models\Subject;
use App\Models\User;
use App\Photos\PhotoPublisher;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Site\MakesPublicPieces;
use Tests\Support\Site\WithoutBuiltFiles;
use Tests\TestCase;

/**
 * The publication boundary seen from outside (Phase 4 plan, sections 3 and
 * 6): a recognisable value is planted in every private field, and every
 * public page's response, the props included, is searched for it. Then
 * every state of a piece and a photograph is checked for the same answer,
 * shown or "not found".
 */
class PublicBoundaryTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;
    use WithoutBuiltFiles;

    /** @var array<string, string> what => planted value */
    private array $markers = [];

    private Artwork $piece;

    private Page $pictured;

    /** @var array<string, string> what => address of a subject no public piece has */
    private array $hiddenSubjects = [];

    private Series $series;

    /** @var list<string> */
    private array $hiddenSeries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
    }

    /**
     * Plants a marker in every private field there is.
     */
    private function plant(): void
    {
        $uploader = User::factory()->create(['name' => 'Uploadermarker Person', 'email' => 'uploader-marker@example.test']);

        $this->piece = $this->publicPiece([
            'title' => 'Public Heron',
            'private_note' => 'PRIVATENOTEMARKER',
            'availability' => 'available',
            'price_cents' => 1234567,
            'sort_order' => 7777331,
        ], subjects: ['wildlife']);
        // Straight to the table: the model would count the change as a save.
        DB::table('artworks')->where('id', $this->piece->id)->update([
            'source_ref' => 'SOURCEREFMARKER',
            'lock_version' => 987654,
            'last_save_id' => '0d6f8a5c-1111-4b4b-9c9c-5e1ec7ab1e42',
        ]);

        $cover = Photograph::query()->where('artwork_id', $this->piece->id)->firstOrFail();
        $cover->forceFill([
            'original_name' => 'ORIGINALNAMEMARKER.jpg',
            'source_path' => '2026/12/SOURCEPATHMARKER.jpg',
            'source_ref' => 'PHOTOREFMARKER',
            'checksum_sha256' => str_repeat('c0ffee42', 8),
            'upload_id' => 'f3a1c2d4-5e6f-4a7b-8c9d-0e1f2a3b4c5d',
            'uploaded_by' => $uploader->id,
            'byte_size' => 3141592,
        ])->saveQuietly();

        // A staged replacement waiting for her Save, and a staged addition.
        $replacement = $this->photoOf($this->piece, 1000, 1000, ['state' => PhotoState::Staged, 'label' => 'STAGEDLABELMARKER', 'alt_text' => 'STAGEDALTMARKER']);
        $cover->forceFill(['replaced_by_id' => $replacement->id])->saveQuietly();
        $this->photoOf($this->piece, 800, 900, ['state' => PhotoState::Staged, 'label' => 'STAGEDADDMARKER']);
        $this->markers['staged token'] = $replacement->public_token;

        // A removed photograph.
        $removed = $this->photoOf($this->piece, 900, 700, ['label' => 'REMOVEDLABELMARKER', 'alt_text' => 'REMOVEDALTMARKER']);
        $removed->delete();
        $this->markers['removed token'] = $removed->refresh()->public_token;

        // A photograph whose sizes are not made yet.
        $this->photoOf($this->piece, 900, 700, ['label' => 'PENDINGLABELMARKER', 'sizes_state' => 'pending', 'sizes' => null]);

        // A second public photograph, after all of those: the gallery's
        // tile carries it for cycling through, trimmed to what a tile draws.
        $this->photoOf($this->piece, 1200, 1800, [
            'label' => 'Reverse', 'alt_text' => 'The back of the heron',
            'original_name' => 'ALTORIGINALNAMEMARKER.jpg', 'source_path' => '2026/12/ALTSOURCEPATHMARKER.jpg', 'source_ref' => 'ALTPHOTOREFMARKER',
            'checksum_sha256' => str_repeat('a17e42aa', 8), 'uploaded_by' => $uploader->id, 'byte_size' => 2718281,
        ]);
        $this->markers += [
            'second photo original name' => 'ALTORIGINALNAMEMARKER',
            'second photo source path' => 'ALTSOURCEPATHMARKER',
            'second photo source ref' => 'ALTPHOTOREFMARKER',
            'second photo checksum' => str_repeat('a17e42aa', 8),
            'second photo byte size' => '2718281',
        ];

        $print = PrintOption::factory()->create(['artwork_id' => $this->piece->id, 'label' => 'Visible print', 'price_cents' => 7654321, 'stock' => 4242424, 'is_active' => true]);

        // The shop's own records: an order somebody made, with a made-up
        // buyer, and what it holds. None of it is any public page's business.
        $order = Order::factory()->withBuyer()->create([
            'name' => 'Buyermarker Person', 'email' => 'buyer-marker@example.test',
            'shipping_name' => 'Buyermarker Person', 'shipping_line1' => 'SHIPLINEMARKER Street',
            'studio_note' => 'STUDIONOTEMARKER', 'source_hash' => str_repeat('5a17ed00', 8),
        ]);
        OrderItem::factory()->ofPrint($print, $cover, 3)->create(['order_id' => $order->id, 'customer_note' => 'CUSTOMERNOTEMARKER']);
        Reservation::factory()->create(['order_id' => $order->id, 'artwork_id' => null, 'print_option_id' => $print->id, 'quantity' => 3, 'state' => ReservationState::Held, 'close_after' => now()->addHour()]);
        $this->markers += [
            'order number' => $order->number,
            'order token' => $order->public_token,
            'order submission' => $order->submission_key,
            'buyer name' => 'Buyermarker',
            'buyer email' => 'buyer-marker@example.test',
            'buyer address' => 'SHIPLINEMARKER',
            'studio note on an order' => 'STUDIONOTEMARKER',
            'customer note' => 'CUSTOMERNOTEMARKER',
            'visitor hash' => str_repeat('5a17ed00', 8),
        ];
        PrintOption::factory()->create(['artwork_id' => $this->piece->id, 'label' => 'INACTIVEPRINTMARKER', 'price_cents' => 5000, 'is_active' => false]);

        // Pieces that are not public, each with a photograph that would be.
        $draft = Artwork::factory()->create(['title' => 'DRAFTTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($draft, attributes: ['label' => 'DRAFTPHOTOMARKER']);
        $archived = Artwork::factory()->archived()->create(['title' => 'ARCHIVEDTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($archived);
        $trashed = Artwork::factory()->published()->create(['title' => 'TRASHEDTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($trashed);
        $trashed->delete();
        $noPhoto = Artwork::factory()->published()->create(['title' => 'NOPHOTOTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $onlyStaged = Artwork::factory()->published()->create(['title' => 'ONLYSTAGEDTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($onlyStaged, attributes: ['state' => PhotoState::Staged]);

        // Subjects only pieces that are not public have: not on the site.
        foreach (['draft' => $draft, 'archived' => $archived, 'trashed' => $trashed, 'no photo' => $noPhoto, 'only staged' => $onlyStaged] as $what => $hidden) {
            $marker = strtoupper(str_replace(' ', '', $what)).'SUBJECTMARKER';
            $subject = Subject::query()->create(['name' => $marker, 'sort_order' => 60]);
            $hidden->subjects()->attach($subject->id);
            $this->markers["subject of a {$what} piece"] = $marker;
            $this->hiddenSubjects["subject of a {$what} piece"] = '/gallery?subject='.$subject->slug;
        }

        $this->plantSeries($order);

        // Pages that are not on the site.
        Page::factory()->create(['title' => 'DRAFTPAGEMARKER', 'body' => '<p>DRAFTBODYMARKER</p>']);
        Page::factory()->published()->trashed()->create(['title' => 'TRASHEDPAGEMARKER']);
        Page::query()->where('slug', 'contact')->firstOrFail()->forceFill(['body' => '<p>Write to me.</p>', 'meta_description' => 'Contact page'])->save();
        Page::query()->where('slug', 'contact')->firstOrFail()->publish();
        Page::query()->where('slug', 'about')->firstOrFail()->forceFill(['intro' => 'About intro', 'body' => '<p>About body.</p>', 'lock_version' => 987654])->save();
        Page::query()->where('slug', 'about')->firstOrFail()->publish();

        // A page on the site with a picture in its text.
        $this->pictured = Page::factory()->published()->create(['title' => 'Workshops', 'body' => '<p>Words</p>']);
        $picture = Photograph::factory()->forPage($this->pictured)->ready()->create(['alt_text' => 'A placed fox', 'label' => null]);
        $this->pictured->refresh()->forceFill(['body' => '<p>Words</p>'.self::figure($picture)])->saveQuietly();
        app(PhotoPublisher::class)->sync($picture->refresh());

        // A subject in the trash, still attached to the public piece.
        $trashedSubject = Subject::query()->create(['name' => 'TRASHEDSUBJECTMARKER', 'sort_order' => 9]);
        $this->piece->subjects()->attach($trashedSubject->id);
        $trashedSubject->delete();
        $this->hiddenSubjects['subject in the trash'] = '/gallery?subject='.$trashedSubject->slug;

        app(SiteSettings::class)->set(SettingKey::ContactEmail, 'contact-marker@example.test');

        $this->markers += [
            'private note' => 'PRIVATENOTEMARKER',
            'piece source ref' => 'SOURCEREFMARKER',
            'lock version' => '987654',
            'last save id' => '5e1ec7ab1e42',
            'curation order' => '7777331',
            'price' => '12,345',
            'price in cents' => '1234567',
            'print price' => '76,543',
            'print price in cents' => '7654321',
            'print stock' => '4242424',
            'print stock left' => '4242421',
            'sales method' => 'fixed_price',
            'sales method, the other' => 'display_only',
            'sales method field' => 'sales_method',
            'sales method label' => 'For sale at a set price',
            'original name' => 'ORIGINALNAMEMARKER',
            'source path' => 'SOURCEPATHMARKER',
            'photo source ref' => 'PHOTOREFMARKER',
            'checksum' => str_repeat('c0ffee42', 8),
            'upload id' => 'f3a1c2d4-5e6f-4a7b-8c9d-0e1f2a3b4c5d',
            'uploader name' => 'Uploadermarker',
            'uploader email' => 'uploader-marker@example.test',
            'byte size' => '3141592',
            'staged label' => 'STAGEDLABELMARKER',
            'staged alt' => 'STAGEDALTMARKER',
            'staged addition' => 'STAGEDADDMARKER',
            'removed label' => 'REMOVEDLABELMARKER',
            'removed alt' => 'REMOVEDALTMARKER',
            'pending label' => 'PENDINGLABELMARKER',
            'inactive print' => 'INACTIVEPRINTMARKER',
            'draft title' => 'DRAFTTITLEMARKER',
            'draft photo' => 'DRAFTPHOTOMARKER',
            'archived title' => 'ARCHIVEDTITLEMARKER',
            'trashed title' => 'TRASHEDTITLEMARKER',
            'published without a photo' => 'NOPHOTOTITLEMARKER',
            'published with only a staged photo' => 'ONLYSTAGEDTITLEMARKER',
            'draft page' => 'DRAFTPAGEMARKER',
            'draft page body' => 'DRAFTBODYMARKER',
            'trashed page' => 'TRASHEDPAGEMARKER',
            'trashed subject' => 'TRASHEDSUBJECTMARKER',
            'contact email' => 'contact-marker@example.test',
            'studio address' => '/studio',
            'originals disk' => 'photo-originals',
            'derivatives disk' => 'photo-derivatives',
            'sign-in link' => '/login',
        ];
    }

    /**
     * Made to order (Phase 5, work package 6): one series on the site,
     * with a marker in everything about it that is not public, and series
     * that are not on the site at all. With the shop off, as here, its
     * prices are private too.
     */
    private function plantSeries(Order $order): void
    {
        $this->series = Series::factory()->orderedDirectly()->create([
            'title' => 'Public Felted Animals', 'base_price_cents' => 8642100, 'sort_order' => 8888442, 'note_prompt' => 'Public prompt',
        ]);
        DB::table('series')->where('id', $this->series->id)->update(['source_ref' => 'SERIESSOURCEREFMARKER', 'lock_version' => 876543, 'last_save_id' => '0d6f8a5c-2222-4b4b-9c9c-5e1ec7ab1e42']);
        $shown = Photograph::factory()->ready()->forSeries($this->series)->create(['label' => 'Pig', 'alt_text' => 'A felted pig', 'original_name' => 'SERIESORIGINALNAMEMARKER.jpg', 'source_ref' => 'SERIESPHOTOREFMARKER']);
        $staged = Photograph::factory()->ready()->forSeries($this->series)->staged()->create(['label' => 'SERIESSTAGEDLABELMARKER', 'alt_text' => 'SERIESSTAGEDALTMARKER']);
        $removed = Photograph::factory()->ready()->forSeries($this->series)->create(['label' => 'SERIESREMOVEDLABELMARKER']);
        $removed->delete();
        $style = SeriesStyle::factory()->for($this->series)->create(['label' => 'Pig', 'price_adjustment_cents' => 1357900, 'sort_order' => 0]);
        $retired = SeriesStyle::factory()->for($this->series)->inactive()->create(['label' => 'INACTIVESTYLEMARKER', 'sort_order' => 1]);

        foreach ([[$style, $shown], [$style, $staged], [$style, $removed], [$retired, $shown]] as [$of, $photo]) {
            DB::table('photograph_series_style')->insert(['series_style_id' => $of->id, 'photograph_id' => $photo->id, 'position' => 0]);
        }

        DB::table('series_options')->insert(['series_id' => $this->series->id, 'group_label' => 'OPTIONGROUPMARKER', 'label' => 'OPTIONLABELMARKER', 'price_adjustment_cents' => 2468000, 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->series->publish();

        // Somebody's order of one, with her note.
        OrderItem::factory()->madeToOrder($this->series)->create(['order_id' => $order->id, 'series_style_id' => $style->id, 'customer_note' => 'MADENOTEMARKER', 'options' => ['style' => 'ORDEREDSTYLEMARKER']]);

        // Series that are not on the site, each with a photograph that would be.
        $draft = Series::factory()->create(['title' => 'DRAFTSERIESMARKER', 'summary' => 'DRAFTSERIESSUMMARYMARKER']);
        Photograph::factory()->ready()->forSeries($draft)->create();
        $hidden = Series::factory()->archived()->create(['title' => 'HIDDENSERIESMARKER']);
        Photograph::factory()->ready()->forSeries($hidden)->create();
        $trashed = Series::factory()->published()->trashed()->create(['title' => 'TRASHEDSERIESMARKER']);
        Photograph::factory()->ready()->forSeries($trashed)->create();
        Series::factory()->published()->create(['title' => 'NOPHOTOSERIESMARKER']);

        $this->hiddenSeries = ['/made-to-order/'.$hidden->slug, '/made-to-order/'.$trashed->slug, '/made-to-order/draftseriesmarker', '/contact?series='.$hidden->slug];

        $this->markers += [
            'series source ref' => 'SERIESSOURCEREFMARKER',
            'series lock version' => '876543',
            'series order' => '8888442',
            'series price, the shop being off' => '86,421',
            'series price in cents' => '8642100',
            'style price' => '13,579',
            'style price in cents' => '1357900',
            'series photo name' => 'SERIESORIGINALNAMEMARKER',
            'series photo ref' => 'SERIESPHOTOREFMARKER',
            'staged series photo' => 'SERIESSTAGED',
            'staged series photo address' => $staged->public_token,
            'removed series photo' => 'SERIESREMOVEDLABELMARKER',
            'removed series photo address' => $removed->refresh()->public_token,
            'style not offered' => 'INACTIVESTYLEMARKER',
            'series option group' => 'OPTIONGROUPMARKER',
            'series option' => 'OPTIONLABELMARKER',
            'series option price' => '24,680',
            'a buyer\'s note on a made-to-order piece' => 'MADENOTEMARKER',
            'the style an order kept' => 'ORDEREDSTYLEMARKER',
            'draft series' => 'DRAFTSERIESMARKER',
            'draft series summary' => 'DRAFTSERIESSUMMARYMARKER',
            'hidden series' => 'HIDDENSERIESMARKER',
            'trashed series' => 'TRASHEDSERIESMARKER',
            'series without a photograph' => 'NOPHOTOSERIESMARKER',
            'order mode' => 'approved_first',
            'order mode, the other' => '"direct"',
            'order mode label' => 'Bought directly',
        ];
    }

    /**
     * @return list<string>
     */
    private function publicAddresses(): array
    {
        return [
            '/',
            '/gallery',
            '/gallery?collection=stones',
            '/gallery?subject=wildlife',
            '/gallery?collection=stones&subject=wildlife',
            '/artwork/'.$this->piece->slug,
            '/about',
            '/contact',
            '/contact?piece='.$this->piece->slug,
            '/contact?piece=draft-title-marker',
            '/'.$this->pictured->slug,
            '/artwork/draft-title-marker',
            '/no-such-page',
            // The shop is off: its addresses are "not found" like any other.
            '/cart',
            '/checkout',
            '/order/'.str_repeat('a', 64),
            '/made-to-order',
            '/made-to-order/'.$this->series->slug,
            '/made-to-order/'.$this->series->slug.'?style=pig',
            '/made-to-order/'.$this->series->slug.'?style=inactivestylemarker',
            '/contact?series='.$this->series->slug,
            ...$this->hiddenSeries,
            ...array_values($this->hiddenSubjects),
        ];
    }

    public function test_no_private_value_reaches_any_public_page(): void
    {
        $this->plant();
        $owner = User::factory()->owner()->create(['email' => 'signed-in-owner-marker@example.test', 'name' => 'Ownermarker']);
        $this->markers['signed-in email'] = 'signed-in-owner-marker@example.test';
        $this->markers['signed-in name'] = 'Ownermarker';

        foreach ([null, $owner] as $viewer) {
            foreach ($this->publicAddresses() as $address) {
                $request = $viewer !== null ? $this->actingAs($viewer) : $this;
                $response = $request->get($address);
                // The page as sent, and its props written out again without
                // JSON's escaped slashes, so "/studio" is found either way.
                $body = $this->withoutBuiltFiles((string) $response->getContent())."\n".json_encode($response->viewData('page'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                $this->assertStringContainsString('data-page', $body, "{$address} is an Inertia page");

                foreach ($this->markers as $what => $marker) {
                    $this->assertStringNotContainsString($marker, $body, "The {$what} appears on {$address}".($viewer ? ' (signed in)' : ''));
                }
            }
        }
    }

    /**
     * What search engines are given (D-149): the sitemap and robots.txt
     * hold nothing private either, and the sitemap names only what is on
     * the site. (The head of every page is part of the pages searched
     * above; here it is searched on its own, as the host writes it.)
     */
    public function test_no_private_value_reaches_the_sitemap_robots_or_any_head(): void
    {
        $this->plant();
        config(['site.allow_indexing' => true, 'inertia.ssr.enabled' => false]);

        $sitemap = $this->get('/sitemap.xml')->assertOk()->streamedContent();
        $robots = (string) $this->get('/robots.txt')->assertOk()->getContent();

        foreach ($this->markers as $what => $marker) {
            $this->assertStringNotContainsString($marker, $sitemap, "The {$what} appears in the sitemap");

            // robots.txt names the studio and the sign-in page on purpose,
            // to keep crawlers out of them: both are the application's own
            // addresses, not anything stored.
            if (! in_array($what, ['studio address', 'sign-in link'], true)) {
                $this->assertStringNotContainsString($marker, $robots, "The {$what} appears in robots.txt");
            }
        }

        $this->assertSame(1, substr_count($sitemap, '/artwork/'), 'only the public piece is listed');
        $this->assertStringContainsString('/artwork/'.$this->piece->slug.'<', $sitemap);
        $this->assertStringNotContainsString('marker', strtolower($sitemap));

        foreach ($this->publicAddresses() as $address) {
            $html = (string) $this->get($address)->getContent();
            $this->assertSame(1, preg_match('#<head>(.*?)</head>#s', $html, $match), "{$address} has a head");
            // The tags this application writes, not the scripts and styles around them.
            preg_match_all('#<(?:title|meta|link rel="canonical")[^>]*>(?:[^<]*</title>)?#', $match[1], $tags);
            $head = implode("\n", $tags[0]);

            $this->assertStringContainsString('<title', $head, $address);

            foreach ($this->markers as $what => $marker) {
                $this->assertStringNotContainsString($marker, $head, "The {$what} appears in the head of {$address}");
            }
        }

        // The share picture of the piece is its live photograph, at the public address.
        $this->get('/artwork/'.$this->piece->slug)->assertInertia(fn ($page) => $page
            ->where('meta.image.url', fn (string $url) => str_contains($url, '/storage/photos/'.Photograph::query()->where('artwork_id', $this->piece->id)->where('state', PhotoState::Live)->whereNotNull('sizes')->orderBy('position')->firstOrFail()->public_token.'/'))
        );
    }

    /**
     * The gallery's tile: the first public photograph as its picture, and
     * of the others only the public one, with a fixed list of fields.
     * Nothing staged, removed or not yet made is among them.
     */
    public function test_a_gallery_tile_carries_only_public_photographs_and_only_what_a_tile_draws(): void
    {
        $this->plant();
        $live = Photograph::query()->where('artwork_id', $this->piece->id)->where('state', PhotoState::Live)->whereNotNull('sizes')->orderBy('position')->get();
        $this->assertCount(2, $live);

        $this->get('/gallery')->assertInertia(fn ($page) => $page
            ->has('pieces', 1)
            ->where('pieces.0.image', fn ($image) => $this->labelsOf([collect($image)->all()]) === ['Front'])
            ->where('pieces.0.image.src', fn (string $src) => str_contains($src, '/storage/photos/'.$live[0]->public_token.'/'))
            ->has('pieces.0.photos', 1)
            ->where('pieces.0.photos.0', function ($photo) use ($live): bool {
                $photo = collect($photo)->all();
                // Not her label for it ("Reverse"), and no caption: she wrote none.
                $this->assertSame(['alt', 'height', 'src', 'srcSet', 'width'], collect(array_keys($photo))->sort()->values()->all());
                $this->assertSame('The back of the heron', $photo['alt']);
                $this->assertSame(['Reverse'], $this->labelsOf([$photo]));
                $this->assertSame([1200, 1800], [$photo['width'], $photo['height']]);
                $this->assertStringContainsString('/storage/photos/'.$live[1]->public_token.'/', $photo['src']);
                $this->assertSame(3, substr_count($photo['srcSet'], '/storage/photos/'.$live[1]->public_token.'/'));

                return true;
            })
        );

        // No other list carries them.
        $this->get('/')->assertInertia(fn ($page) => $page->has('featured.pieces', 1)->missing('featured.pieces.0.photos')->missing('featured.lead'));
    }

    public function test_the_public_piece_itself_is_shown_with_its_public_fields(): void
    {
        $this->plant();

        $this->get('/artwork/'.$this->piece->slug)
            ->assertOk()
            ->assertSee('Public Heron')
            ->assertSee('Visible print')
            ->assertInertia(fn ($page) => $page
                ->component('site/artwork')
                ->has('piece.views', 2)
                ->where('piece.views', fn ($views) => $this->labelsOf(collect($views)->map(fn ($view) => collect($view)->all())->all()) === ['Front', 'Reverse'])
                ->where('piece.original', ['state' => 'available'])
                ->missing('piece.printFlag')
                ->missing('piece.prints.0.price')
                ->where('auth.user', null)
            );
    }

    public function test_the_public_series_itself_is_shown_with_its_public_fields_and_no_price(): void
    {
        $this->plant();

        $list = $this->get('/made-to-order')->assertOk()->viewData('page')['props']['series'];
        $this->assertSame(['Public Felted Animals'], array_column($list, 'title'));
        $this->assertArrayNotHasKey('price', $list[0]);

        $shown = $this->get('/made-to-order/'.$this->series->slug.'?style=pig')->assertOk()->viewData('page')['props']['series'];
        $this->assertSame(['Pig'], array_column($shown['styles'], 'label'));
        $this->assertSame(['Pig'], $this->labelsOf($shown['views']), 'only the photograph that can be shown');
        $this->assertSame('pig', $shown['style']);
        $this->assertArrayNotHasKey('price', $shown);
        $this->assertArrayNotHasKey('cart', $shown);

        foreach ($this->hiddenSeries as $address) {
            if (str_starts_with($address, '/made-to-order/')) {
                $this->get($address)->assertNotFound();
            }
        }
    }

    public function test_the_gallery_lists_only_the_public_piece(): void
    {
        $this->plant();

        $this->get('/gallery')->assertInertia(fn ($page) => $page
            ->has('pieces', 1)
            ->where('pieces.0.title', 'Public Heron')
            ->where('pagination.total', 1)
        );
    }

    public function test_props_are_built_from_views_never_from_models(): void
    {
        $this->plant();

        foreach ($this->publicAddresses() as $address) {
            $props = $this->get($address)->viewData('page')['props'];

            if ($address === '/'.$this->pictured->slug) {
                $this->assertSame('picture', $props['page']['body'][1]['type'] ?? null, 'The page with a picture shows it');
            }

            $keys = [];
            array_walk_recursive($props, function ($value, $key) use (&$keys): void {
                $keys[] = (string) $key;
            });

            foreach (['id', 'photo', 'artwork_id', 'category_id', 'subject_id', 'page_id', 'photo_id', 'user_id', 'uploaded_by', 'replaced_by_id', 'upload_id', 'last_save_id', 'save_id', 'lock_version', 'key', 'token', 'created_at', 'updated_at', 'deleted_at', 'published_at', 'status_value', 'public_token', 'sizes_state', 'is_featured', 'is_system'] as $forbidden) {
                $this->assertNotContains($forbidden, $keys, "{$address} sends a model field: {$forbidden}");
            }

            // Nor anything else named like a record's number or a token.
            foreach ($keys as $key) {
                $this->assertDoesNotMatchRegularExpression('/(^|_)(id|ids|key|token)$|[a-z](Id|Ids|Key|Token)$/', $key, "{$address} sends a field named like a record number or a token: {$key}");
            }
        }
    }

    public function test_prices_are_shown_only_when_the_shop_is_on(): void
    {
        $this->plant();
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, true);

        $this->get('/artwork/'.$this->piece->slug)->assertInertia(fn ($page) => $page
            ->where('piece.original', ['state' => 'available', 'price' => '$12,345.67'])
            ->where('piece.printFlag', ['price' => '$76,543.21'])
            ->where('piece.prints.0.price', '$76,543.21')
        );
        $this->get('/gallery')->assertInertia(fn ($page) => $page
            ->where('pieces.0.original', ['state' => 'available', 'price' => '$12,345.67'])
            ->where('pieces.0.print', ['price' => '$76,543.21'])
        );
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function pieceStates(): array
    {
        return [
            'published, live photo with sizes' => ['published', true],
            'draft' => ['draft', false],
            'hidden (archived)' => ['archived', false],
            'published, then taken off the site' => ['unpublished', false],
            'published, in the trash' => ['trashed', false],
            'published, photo staged only' => ['staged', false],
            'published, photo removed' => ['removed', false],
            'published, photo still being prepared' => ['pending', false],
            'published, photo failed' => ['failed', false],
            'published, photo regenerating' => ['regenerating', true],
            'published, no photo' => ['none', false],
        ];
    }

    #[DataProvider('pieceStates')]
    public function test_each_state_of_a_piece_is_shown_or_not_found(string $state, bool $public): void
    {
        $piece = Artwork::factory()->create(['title' => 'State piece', 'category_id' => $this->collection('stones')->id]);

        $photo = match ($state) {
            'none' => null,
            'staged' => $this->photoOf($piece, attributes: ['state' => PhotoState::Staged]),
            'pending' => $this->photoOf($piece, attributes: ['sizes_state' => 'pending', 'sizes' => null]),
            'failed' => $this->photoOf($piece, attributes: ['sizes_state' => 'failed', 'sizes' => null]),
            'regenerating' => $this->photoOf($piece, attributes: ['sizes_state' => 'regenerating']),
            default => $this->photoOf($piece),
        };

        if ($state !== 'draft') {
            $piece->publish();
        }

        match ($state) {
            'archived' => $piece->archive(),
            'unpublished' => $piece->unpublish(),
            'trashed' => $piece->delete(),
            'removed' => $photo?->delete(),
            default => null,
        };

        $slug = $piece->refresh()->slug ?? 'state-piece';
        $response = $this->get('/artwork/'.$slug);

        if ($public) {
            $response->assertOk()->assertInertia(fn ($page) => $page->component('site/artwork'));
        } else {
            $response->assertNotFound()->assertInertia(fn ($page) => $page->component('site/not-found'));
        }

        $this->get('/gallery')->assertInertia(fn ($page) => $page->where('pagination.total', $public ? 1 : 0));
        $this->get('/')->assertInertia(fn ($page) => $public ? $page->has('featured.pieces', 1) : $page->where('featured', null));
    }

    /**
     * What an address answers, with the address itself taken out (the page
     * object names it, and whoever asked knows it already): the status, the
     * headers that describe the answer, and the whole body.
     *
     * @return array{status: int, headers: array<string, string|null>, body: string}
     */
    private function answer(string $address): array
    {
        $response = $this->get($address);
        $body = (string) $response->getContent();
        // The page object, read and written back without its address.
        $body = (string) preg_replace_callback('#(<script data-page="app" type="application/json">)(.*?)(</script>)#s', function (array $match): string {
            $page = json_decode(html_entity_decode($match[2]), true, flags: JSON_THROW_ON_ERROR);
            unset($page['url']);

            return $match[1].json_encode($page, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).$match[3];
        }, $body, -1, $pages);

        $this->assertSame(1, $pages, "{$address} has one page object");

        return [
            'status' => $response->getStatusCode(),
            'headers' => [
                'cache-control' => $response->headers->get('Cache-Control'),
                'content-type' => $response->headers->get('Content-Type'),
                'vary' => $response->headers->get('Vary'),
            ],
            'body' => $body,
        ];
    }

    public function test_drafts_hidden_trashed_and_unknown_addresses_look_the_same(): void
    {
        $this->publicPiece(subjects: ['wildlife']);
        $stones = ['category_id' => $this->collection('stones')->id];
        $draft = Artwork::factory()->create($stones);
        $this->photoOf($draft);
        $archived = Artwork::factory()->archived()->create($stones);
        $this->photoOf($archived);
        $trashed = Artwork::factory()->published()->create($stones);
        $this->photoOf($trashed);
        $trashed->delete();
        $unpublished = Artwork::factory()->published()->create($stones);
        $this->photoOf($unpublished);
        $unpublished->unpublish();
        $noPhoto = Artwork::factory()->published()->create($stones);

        $draftPage = Page::factory()->create(['title' => 'Workshops', 'body' => '<p>Soon</p>']);
        $trashedPage = Page::factory()->published()->create(['title' => 'Old news']);
        $trashedPageSlug = (string) $trashedPage->slug;
        $trashedPage->delete();
        $hiddenPage = Page::factory()->published()->create(['title' => 'Was there']);
        $hiddenPage->unpublish();

        // A subject only a draft has, one in the trash on a public piece,
        // and a collection with no public piece.
        $draftSubject = Subject::query()->create(['name' => 'Commission', 'sort_order' => 50]);
        $draft->subjects()->attach($draftSubject->id);
        $trashedSubject = Subject::query()->create(['name' => 'Retired', 'sort_order' => 51]);
        Artwork::query()->published()->firstOrFail()->subjects()->attach($trashedSubject->id);
        $trashedSubject->delete();
        $archived->update(['category_id' => $this->collection('painted-objects')->id]);

        // The first answer of a test also preloads the fonts (Vite tells a
        // process once; each real request is a process of its own).
        $this->answer('/artwork/never-existed');
        $unknown = $this->answer('/artwork/never-existed');
        $unknownInGallery = $this->answer('/gallery?subject=never-existed');

        foreach ([$unknown, $unknownInGallery] as $answer) {
            $this->assertSame(404, $answer['status']);
            $this->assertStringContainsString('"component":"site/not-found"', $answer['body']);
        }

        foreach ([
            'draft piece' => '/artwork/'.Str::slug($draft->title),
            'archived piece' => '/artwork/'.$archived->slug,
            'trashed piece' => '/artwork/'.$trashed->slug,
            'unpublished piece' => '/artwork/'.$unpublished->slug,
            'piece with no photograph' => '/artwork/'.$noPhoto->refresh()->slug,
            'unknown page' => '/never-existed',
            'draft page' => '/'.Str::slug($draftPage->title),
            'trashed page' => '/'.$trashedPageSlug,
            'unpublished page' => '/'.$hiddenPage->slug,
            'About, not written yet' => '/about',
            'unknown subject' => '/gallery?subject=no-such-subject',
            'subject of a draft only' => '/gallery?subject='.$draftSubject->slug,
            'subject in the trash' => '/gallery?subject='.$trashedSubject->slug,
            'unknown collection' => '/gallery?collection=never-existed',
            'collection with no public piece' => '/gallery?collection=painted-objects',
            'both' => '/gallery?collection=painted-objects&subject='.$draftSubject->slug,
        ] as $what => $address) {
            // The menu marks the section the address is in (the gallery's,
            // or none), which whoever asked knows already.
            $reference = str_starts_with($address, '/gallery') ? $unknownInGallery : $unknown;
            $this->assertSame($reference, $this->answer($address), "The {$what} ({$address}) is not answered exactly as an unknown address.");
        }
    }

    public function test_an_unpublished_or_trashed_page_is_not_found(): void
    {
        $draft = Page::factory()->create(['title' => 'Workshops']);
        $published = Page::factory()->published()->create(['title' => 'Classes']);
        $gone = Page::factory()->published()->create(['title' => 'Old news']);
        $slug = (string) $gone->slug;
        $gone->delete();
        $hidden = Page::factory()->published()->create(['title' => 'Was there']);
        $hidden->unpublish();

        $this->get('/'.Str::slug($draft->title))->assertNotFound();
        $this->get('/'.$published->slug)->assertOk()->assertSee('Classes');
        $this->get('/'.$slug)->assertNotFound();
        $this->get('/'.$hidden->slug)->assertNotFound();
        // About and Contact are drafts with no words until she writes them.
        $this->get('/about')->assertNotFound();
        $this->get('/contact')->assertNotFound();
    }

    private static function figure(Photograph $photo): string
    {
        return '<figure data-photo="'.$photo->id.'"></figure>';
    }

    /**
     * A published page whose saved text places a live picture, a staged one
     * and one removed after the text was saved, with a fourth picture
     * uploaded and never placed (D-133).
     *
     * @return array{page: Page, placed: Photograph, hidden: array<string, Photograph>}
     */
    private function pageWithPictures(): array
    {
        $page = Page::factory()->published()->create(['title' => 'Workshops', 'body' => '<p>Words</p>']);
        $make = fn (string $alt, bool $staged = false) => Photograph::factory()->forPage($page)->ready()
            ->create(['alt_text' => $alt, 'label' => null, 'state' => $staged ? PhotoState::Staged : PhotoState::Live]);

        $placed = $make('A placed fox');
        $staged = $make('STAGEDPAGEPICTUREMARKER', staged: true);
        $removed = $make('REMOVEDPAGEPICTUREMARKER');
        $unplaced = $make('UNPLACEDPAGEPICTUREMARKER');

        // As if saved outside the editor: the text places all but one.
        $page->refresh()->forceFill([
            'body' => '<p>Before</p>'.self::figure($placed).'<p>Between</p>'.self::figure($staged).self::figure($removed).'<p>After</p>',
        ])->saveQuietly();
        $removed->delete();

        return ['page' => $page->refresh(), 'placed' => $placed->refresh(), 'hidden' => [
            'staged' => $staged->refresh(),
            'removed' => $removed->refresh(),
            'unplaced' => $unplaced->refresh(),
        ]];
    }

    public function test_a_published_pages_placed_picture_appears_by_its_public_address_only(): void
    {
        ['page' => $page, 'placed' => $placed] = $this->pageWithPictures();

        $response = $this->get('/'.$page->slug)->assertOk()->assertInertia(fn ($inertia) => $inertia
            ->component('site/page')
            ->where('page.body.0', ['type' => 'text', 'html' => '<p>Before</p>'])
            ->where('page.body.1.type', 'picture')
            ->where('page.body.1.alt', 'A placed fox')
            ->where('page.body.1.width', 2400)
            ->where('page.body.1.height', 1600)
            ->where('page.body.2', ['type' => 'text', 'html' => '<p>Between</p>'])
            ->where('page.body.3', ['type' => 'text', 'html' => '<p>After</p>'])
            ->missing('page.body.4')
        );

        $picture = $response->viewData('page')['props']['page']['body'][1];
        $prefix = '/storage/'.PhotoPublisher::directory().'/'.$placed->public_token.'/';

        $this->assertStringContainsString($prefix.'gallery.webp', $picture['src']);

        foreach (explode(', ', $picture['srcset']) as $candidate) {
            $this->assertStringContainsString($prefix, $candidate);
        }

        $body = $this->withoutBuiltFiles((string) $response->getContent())."\n".json_encode($response->viewData('page'), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('/studio', $body);
        $this->assertDoesNotMatchRegularExpression('#/sizes/(thumbnail|gallery|full)#', $body);
        $this->assertStringNotContainsString($placed->source_path, $body);
    }

    public function test_a_staged_removed_or_unplaced_picture_never_appears_on_the_site(): void
    {
        ['page' => $page, 'hidden' => $hidden] = $this->pageWithPictures();
        // About places the same kinds of picture; the home page's teaser
        // shows its words only.
        $about = Page::query()->where('slug', 'about')->firstOrFail();
        $aboutPicture = Photograph::factory()->forPage($about)->ready()->create(['alt_text' => 'ABOUTPICTUREMARKER']);
        $about->refresh()->forceFill(['intro' => 'About intro', 'body' => self::figure($aboutPicture).'<p>About words.</p>'])->save();
        $about->refresh()->publish();

        foreach (['/', '/'.$page->slug, '/about', '/gallery', '/no-such-page'] as $address) {
            $response = $this->get($address);
            $body = $this->withoutBuiltFiles((string) $response->getContent())."\n".json_encode($response->viewData('page'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            foreach ($hidden as $what => $photo) {
                $this->assertStringNotContainsString((string) $photo->public_token, $body, "The {$what} picture's address appears on {$address}");
                $this->assertStringNotContainsString((string) $photo->alt_text, $body, "The {$what} picture's description appears on {$address}");
                $this->assertStringNotContainsString('data-photo="'.$photo->id.'"', $body, "The {$what} picture appears on {$address}");
            }
        }

        // The teaser is text: no picture, no markup.
        $home = $this->get('/')->assertInertia(fn ($inertia) => $inertia
            ->where('about.quote', 'About intro')
            ->where('about.text', 'About words.')
        );
        $homeBody = (string) $home->getContent()."\n".json_encode($home->viewData('page'), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString((string) $aboutPicture->refresh()->public_token, $homeBody);
        $this->assertStringNotContainsString('ABOUTPICTUREMARKER', $homeBody);
        $this->assertStringNotContainsString('figure', (string) json_encode($home->viewData('page')['props']));

        // On the About page itself, the picture is shown.
        $this->get('/about')->assertInertia(fn ($inertia) => $inertia
            ->where('page.body.0.type', 'picture')
            ->where('page.body.0.alt', 'ABOUTPICTUREMARKER')
        );
    }

    public function test_a_page_with_only_hidden_pictures_shows_its_words_only_and_a_draft_page_shows_none(): void
    {
        ['page' => $page, 'placed' => $placed] = $this->pageWithPictures();

        $page->unpublish();
        $response = $this->get('/'.$page->slug)->assertNotFound();
        $this->assertStringNotContainsString((string) $placed->public_token, (string) $response->getContent());

        $page->refresh()->publish();
        $placed->delete();

        $this->get('/'.$page->slug)->assertOk()->assertInertia(fn ($inertia) => $inertia
            ->where('page.body', [
                ['type' => 'text', 'html' => '<p>Before</p>'],
                ['type' => 'text', 'html' => '<p>Between</p>'],
                ['type' => 'text', 'html' => '<p>After</p>'],
            ])
        );
    }

    /**
     * D-130 gives each public page a purpose-built list of fields: a
     * picture in a page's text is given by its public address only, never
     * by its photograph's number (from the independent review).
     */
    public function test_page_picture_blocks_carry_no_database_id(): void
    {
        $page = Page::factory()->published()->create(['title' => 'Workshops', 'body' => '<p>Words</p>']);
        $photo = Photograph::factory()->forPage($page)->ready()->create(['alt_text' => 'A fox', 'label' => null]);
        // A recognisable id, so the response can be searched for it.
        DB::table('photographs')->where('id', $photo->id)->update(['id' => 987123]);
        $photo = Photograph::query()->findOrFail(987123);
        $page->refresh()->forceFill(['body' => '<p>Before</p><figure data-photo="987123"></figure>'])->saveQuietly();
        app(PhotoPublisher::class)->sync($photo);

        $response = $this->get('/'.$page->slug)->assertOk();
        $block = $response->viewData('page')['props']['page']['body'][1] ?? null;

        $this->assertSame('picture', $block['type'] ?? null, 'The picture is shown');
        $this->assertArrayNotHasKey('photo', $block, 'A public picture block carries the photograph\'s database id.');
        $this->assertStringNotContainsString('987123', (string) $response->getContent());
    }

    /**
     * Rich text is cleaned when it is saved, and again on its way to a
     * public page: text written past the model (a raw update, an import, a
     * restored backup) is shown harmless, and with no image but the photo
     * publisher's.
     */
    public function test_rich_text_written_past_the_model_is_shown_harmless(): void
    {
        $piece = $this->publicPiece();
        $page = Page::factory()->published()->create(['title' => 'Workshops', 'body' => '<p>Words</p>']);
        $other = Page::factory()->published()->create(['title' => 'Classes', 'body' => '<p>Words</p>']);
        $foreign = Photograph::factory()->forPage($other)->ready()->create(['alt_text' => 'FOREIGNPICTUREMARKER']);
        $other->refresh()->forceFill(['body' => self::figure($foreign)])->saveQuietly();
        app(PhotoPublisher::class)->sync($foreign->refresh());
        $hostile = '<p>Kept words</p><script>STEAL()</script>'
            .'<p><img src="https://elsewhere.example/a.jpg" onerror="STEAL()">'
            .'<a href="javascript:STEAL()">go</a> <a href="https://example.com/" onclick="STEAL()">ok</a></p>'
            .'<iframe src="https://elsewhere.example/"></iframe>'
            .self::figure($foreign);

        DB::table('artworks')->where('id', $piece->id)->update(['description' => $hostile]);
        DB::table('pages')->where('id', $page->id)->update(['body' => $hostile]);

        foreach (['/artwork/'.$piece->slug, '/'.$page->slug] as $address) {
            $response = $this->get($address)->assertOk()->assertSee('Kept words');
            $props = $response->viewData('page')['props'];
            if (isset($props['piece'])) {
                $shown = (string) $props['piece']['description'];
            } else {
                // Text only: the other page's picture is not one of this page's.
                $this->assertSame(['text'], array_values(array_unique(array_column($props['page']['body'], 'type'))));
                $shown = implode('', array_column($props['page']['body'], 'html'));
            }

            $all = (string) $response->getContent()."\n".json_encode($props, JSON_UNESCAPED_SLASHES);

            // The page's own markup has scripts, pictures and figures; the text has none.
            foreach (['script', '<img', 'figure'] as $harm) {
                $this->assertStringNotContainsString($harm, $shown, "{$harm} on {$address}");
            }

            foreach (['STEAL', '<script>', 'onerror', 'onclick', 'javascript:', 'iframe', 'elsewhere.example', 'data-photo', 'FOREIGNPICTUREMARKER', (string) $foreign->public_token] as $harm) {
                $this->assertStringNotContainsString($harm, $all, "{$harm} on {$address}");
            }

            $this->assertStringContainsString('<a href="https://example.com/" rel="noopener noreferrer">ok</a>', $shown, $address);
        }
    }

    public function test_public_images_are_addresses_on_the_public_disk_only(): void
    {
        $piece = $this->publicPiece(photos: 2);
        // The page data is JSON with escaped slashes; only the dev server's
        // server rendering adds plain addresses, and CI has none.
        $body = str_replace('\\/', '/', (string) $this->get('/artwork/'.$piece->slug)->assertOk()->getContent());

        foreach (Photograph::query()->where('artwork_id', $piece->id)->get() as $photo) {
            $this->assertStringContainsString('/storage/photos/'.$photo->public_token.'/full.webp', $body);
            $this->assertStringContainsString('/storage/photos/'.$photo->public_token.'/thumbnail.webp', $body);
        }

        $this->assertStringNotContainsString('/studio/', $body);
        $this->assertDoesNotMatchRegularExpression('#/sizes/(thumbnail|gallery|full)#', $body);
    }
}
