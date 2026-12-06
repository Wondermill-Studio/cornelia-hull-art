<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoState;
use App\Enums\SettingKey;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Models\Subject;
use App\Models\User;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Site\MakesPublicPieces;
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

    /** @var array<string, string> what => planted value */
    private array $markers = [];

    private Artwork $piece;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        config(['site.show_prices' => false]);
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

        PrintOption::factory()->create(['artwork_id' => $this->piece->id, 'label' => 'Visible print', 'price_cents' => 7654321, 'is_active' => true]);
        PrintOption::factory()->create(['artwork_id' => $this->piece->id, 'label' => 'INACTIVEPRINTMARKER', 'price_cents' => 5000, 'is_active' => false]);

        // Pieces that are not public, each with a photograph that would be.
        $draft = Artwork::factory()->create(['title' => 'DRAFTTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($draft, attributes: ['label' => 'DRAFTPHOTOMARKER']);
        $archived = Artwork::factory()->archived()->create(['title' => 'ARCHIVEDTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($archived);
        $trashed = Artwork::factory()->published()->create(['title' => 'TRASHEDTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($trashed);
        $trashed->delete();
        Artwork::factory()->published()->create(['title' => 'NOPHOTOTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $onlyStaged = Artwork::factory()->published()->create(['title' => 'ONLYSTAGEDTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($onlyStaged, attributes: ['state' => PhotoState::Staged]);

        // Pages that are not on the site.
        Page::factory()->create(['title' => 'DRAFTPAGEMARKER', 'body' => '<p>DRAFTBODYMARKER</p>']);
        Page::factory()->published()->trashed()->create(['title' => 'TRASHEDPAGEMARKER']);
        Page::query()->where('slug', 'contact')->firstOrFail()->forceFill(['body' => '<p>Write to me.</p>', 'meta_description' => 'Contact page'])->save();
        Page::query()->where('slug', 'contact')->firstOrFail()->publish();
        Page::query()->where('slug', 'about')->firstOrFail()->forceFill(['intro' => 'About intro', 'body' => '<p>About body.</p>', 'lock_version' => 987654])->save();
        Page::query()->where('slug', 'about')->firstOrFail()->publish();

        $trashedSubject = Subject::query()->create(['name' => 'TRASHEDSUBJECTMARKER', 'sort_order' => 9]);
        $this->piece->subjects()->attach($trashedSubject->id);
        $trashedSubject->delete();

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
            '/artwork/draft-title-marker',
            '/no-such-page',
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
                $body = (string) $response->getContent()."\n".json_encode($response->viewData('page'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                $this->assertStringContainsString('data-page', $body, "{$address} is an Inertia page");

                foreach ($this->markers as $what => $marker) {
                    $this->assertStringNotContainsString($marker, $body, "The {$what} appears on {$address}".($viewer ? ' (signed in)' : ''));
                }
            }
        }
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
                ->has('piece.views', 1)
                ->where('piece.views.0.label', 'Front')
                ->missing('piece.price')
                ->missing('piece.prints.0.price')
                ->where('auth.user', null)
            );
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
            $keys = [];
            array_walk_recursive($props, function ($value, $key) use (&$keys): void {
                $keys[] = (string) $key;
            });

            foreach (['id', 'artwork_id', 'category_id', 'created_at', 'updated_at', 'deleted_at', 'published_at', 'status_value', 'public_token', 'sizes_state', 'is_featured', 'is_system'] as $forbidden) {
                $this->assertNotContains($forbidden, $keys, "{$address} sends a model field: {$forbidden}");
            }
        }
    }

    public function test_prices_are_shown_only_when_the_setting_is_on(): void
    {
        $this->plant();
        config(['site.show_prices' => true]);

        $this->get('/artwork/'.$this->piece->slug)->assertInertia(fn ($page) => $page
            ->where('piece.price', '$12,345.67')
            ->where('piece.prints.0.price', '$76,543.21')
        );
        $this->get('/gallery')->assertInertia(fn ($page) => $page->where('pieces.0.price', '$12,345.67'));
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

    public function test_drafts_hidden_trashed_and_unknown_addresses_look_the_same(): void
    {
        $draft = Artwork::factory()->create(['category_id' => $this->collection('stones')->id]);
        $archived = Artwork::factory()->archived()->create(['category_id' => $this->collection('stones')->id]);
        $trashed = Artwork::factory()->published()->trashed()->create(['category_id' => $this->collection('stones')->id]);
        $this->photoOf($archived);

        $answers = [];

        foreach (['/artwork/'.Str::slug($draft->title), '/artwork/'.$archived->slug, '/artwork/'.$trashed->slug, '/artwork/never-existed', '/never-existed'] as $address) {
            $response = $this->get($address)->assertNotFound();
            $props = $response->viewData('page')['props'];
            $answers[] = [$response->viewData('page')['component'], $props['meta'], $props['site']];
        }

        $this->assertCount(1, array_unique(array_map('serialize', $answers)), 'Every "not found" is the same page.');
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

    public function test_public_images_are_addresses_on_the_public_disk_only(): void
    {
        $piece = $this->publicPiece(photos: 2);
        $body = (string) $this->get('/artwork/'.$piece->slug)->getContent();

        foreach (Photograph::query()->where('artwork_id', $piece->id)->get() as $photo) {
            $this->assertStringContainsString('/storage/photos/'.$photo->public_token.'/full.webp', $body);
            $this->assertStringContainsString('/storage/photos/'.$photo->public_token.'/thumbnail.webp', $body);
        }

        $this->assertStringNotContainsString('/studio/', $body);
        $this->assertDoesNotMatchRegularExpression('#/sizes/(thumbnail|gallery|full)#', $body);
    }
}
