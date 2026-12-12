<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\Page;
use App\Site\PublicCatalog;
use App\Site\SearchEngines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\Response as SsrResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * What the site tells search engines and link previews (D-148, D-149): the
 * head of each kind of page in the first response, /sitemap.xml,
 * /robots.txt, and the switch that keeps a site out of search engines.
 */
class SearchEnginesTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;

    private const SITE = 'https://www.example-artist.test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        // Addresses come from the configured site address, whatever the
        // request's own host is (here http://localhost).
        config(['app.url' => self::SITE.'/', 'site.allow_indexing' => true]);
        // As on the host, where pages are not rendered on the server: the
        // head is the one resources/views/app.blade.php writes. (With the
        // Vite dev server running, the page's own <Head> would write it.)
        config(['inertia.ssr.enabled' => false]);
    }

    private function publish(string $slug, string $body = '<p>Words.</p>'): Page
    {
        $page = Page::query()->where('slug', $slug)->firstOrFail();
        $page->forceFill(['body' => $body])->save();

        return $page->publish();
    }

    /**
     * The tags in the head of the first response, by name: the title, the
     * canonical link, and each <meta> by its name or property.
     *
     * @return array<string, string>
     */
    private function headOf(TestResponse $response): array
    {
        $html = (string) $response->getContent();
        $this->assertSame(1, preg_match('#<head>(.*?)</head>#s', $html, $match), 'the page has a head');
        $head = $match[1];
        $tags = [];

        if (preg_match('#<title[^>]*>(.*?)</title>#s', $head, $title) === 1) {
            $tags['title'] = html_entity_decode($title[1], ENT_QUOTES | ENT_HTML5);
        }

        if (preg_match('#<link rel="canonical" href="([^"]*)"#', $head, $canonical) === 1) {
            $tags['canonical'] = html_entity_decode($canonical[1], ENT_QUOTES | ENT_HTML5);
        }

        preg_match_all('#<meta (?:name|property)="([^"]+)" content="([^"]*)"#', $head, $metas, PREG_SET_ORDER);

        foreach ($metas as [, $name, $content]) {
            $this->assertArrayNotHasKey($name, $tags, "{$name} appears once");
            $tags[$name] = html_entity_decode($content, ENT_QUOTES | ENT_HTML5);
        }

        return $tags;
    }

    // The head ---------------------------------------------------------------

    public function test_titles_and_descriptions_cannot_break_out_of_the_head_or_the_page_data(): void
    {
        $evil = '</title></script><script>alert(1)</script><!-- "\' onload=x';
        $contact = $this->publish('contact');
        $contact->forceFill(['title' => $evil, 'meta_description' => $evil, 'intro' => $evil])->save();
        $piece = $this->publicPiece(['title' => $evil, 'summary' => $evil.' &lt;script&gt;alert(2)&lt;/script&gt;']);
        $piece->photographs()->firstOrFail()->forceFill(['alt_text' => $evil])->saveQuietly();

        foreach (['/contact', '/artwork/'.$piece->slug, '/gallery', '/'] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();

            $this->assertStringNotContainsString('<script>alert(', $html, $url);
            $this->assertStringNotContainsString('" onload', $html, $url);
            $this->assertSame(1, substr_count($html, '</title>'), $url);
        }

        $this->assertSame($evil.' · Cornelia Hull', $this->headOf($this->get('/contact'))['title'] ?? null, 'and it is shown as the characters typed');
    }

    public function test_a_piece_page_has_its_own_title_description_address_and_picture(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron & "Reeds"', 'summary' => 'A heron <b>standing</b> in the reeds.']);
        $photo = $piece->photographs()->firstOrFail();
        $photo->forceFill(['alt_text' => 'A grey heron painted on a flat stone'])->saveQuietly();

        $response = $this->get('/artwork/'.$piece->slug)->assertOk();
        $head = $this->headOf($response);
        $address = self::SITE.'/artwork/'.$piece->slug;

        $this->assertSame('Heron & "Reeds" · Cornelia Hull', $head['title']);
        $this->assertSame('A heron standing in the reeds.', $head['description']);
        $this->assertSame($address, $head['canonical']);
        $this->assertSame($address, $head['og:url']);
        $this->assertSame('website', $head['og:type']);
        $this->assertSame('Cornelia Hull', $head['og:site_name']);
        $this->assertSame('Heron & "Reeds" · Cornelia Hull', $head['og:title']);
        $this->assertSame('A heron standing in the reeds.', $head['og:description']);
        $this->assertSame('summary_large_image', $head['twitter:card']);
        $this->assertSame($head['og:title'], $head['twitter:title']);
        $this->assertSame($head['og:description'], $head['twitter:description']);
        $this->assertArrayNotHasKey('robots', $head);

        // The picture: the middle published size of the first photograph,
        // at the public address, with that size's own width and height.
        $this->assertMatchesRegularExpression('#/storage/photos/'.$photo->refresh()->public_token.'/gallery\.webp$#', $head['og:image']);
        $this->assertStringStartsWith('http', $head['og:image']);
        $this->assertSame(['1200', '800'], [$head['og:image:width'], $head['og:image:height']]);
        $this->assertSame('A grey heron painted on a flat stone', $head['og:image:alt']);
        $this->assertSame($head['og:image'], $head['twitter:image']);
        $this->assertSame($head['og:image:alt'], $head['twitter:image:alt']);

        // Escaped as text in the page itself.
        $this->assertSame(1, preg_match('#<title[^>]*>Heron &amp; &quot;Reeds&quot; · Cornelia Hull</title>#', (string) $response->getContent()), 'the title is escaped');
        $this->assertStringNotContainsString('<b>standing</b>', (string) preg_replace('#<script.*?</script>#s', '', (string) $response->getContent()));
    }

    public function test_the_share_picture_is_a_published_size_never_larger_than_the_photograph(): void
    {
        // A small photograph: every size is its own 300 by 500 pixels.
        $piece = Artwork::factory()->create(['title' => 'Tiny', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($piece, 300, 500, ['alt_text' => null]);
        $piece->publish();

        $head = $this->headOf($this->get('/artwork/'.$piece->refresh()->slug));

        $this->assertSame(['300', '500'], [$head['og:image:width'], $head['og:image:height']]);
        $this->assertSame('Tiny', $head['og:image:alt'], 'the title when the photograph has no description');
    }

    public function test_the_share_picture_is_only_ever_a_photograph_that_is_public(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron']);
        $public = $piece->photographs()->firstOrFail();
        // Before it in her order: a staged photograph, waiting for a Save.
        $staged = $this->photoOf($piece, attributes: ['state' => PhotoState::Staged, 'position' => 0]);

        $head = $this->headOf($this->get('/artwork/'.$piece->slug));

        $this->assertStringContainsString($public->refresh()->public_token, $head['og:image']);
        $this->assertStringNotContainsString($staged->public_token, (string) $this->get('/artwork/'.$piece->slug)->getContent());
    }

    public function test_home_gallery_and_pages_use_the_first_featured_piece_and_their_own_address(): void
    {
        $this->publicPiece(['title' => 'Plain']);
        $featured = $this->publicPiece(['title' => 'Featured', 'is_featured' => true]);
        $token = $featured->photographs()->firstOrFail()->public_token;
        $this->publish('about');
        $this->publish('contact');

        foreach ([
            '/' => [self::SITE.'/', 'Cornelia Hull'],
            '/gallery' => [self::SITE.'/gallery', 'Gallery · Cornelia Hull'],
            '/gallery?collection=stones' => [self::SITE.'/gallery?collection=stones', 'Stones · Gallery · Cornelia Hull'],
            '/about' => [self::SITE.'/about', 'About · Cornelia Hull'],
            '/contact' => [self::SITE.'/contact', 'Contact · Cornelia Hull'],
        ] as $address => [$canonical, $title]) {
            $head = $this->headOf($this->get($address)->assertOk());

            $this->assertSame($title, $head['title'], $address);
            $this->assertSame($canonical, $head['canonical'], $address);
            $this->assertSame($canonical, $head['og:url'], $address);
            $this->assertStringContainsString($token, $head['og:image'], $address);
            $this->assertNotSame('', $head['description'] ?? '', $address);
            $this->assertArrayNotHasKey('robots', $head, $address);
        }
    }

    public function test_the_canonical_address_leaves_out_a_theme_preview_and_keeps_the_gallery_page(): void
    {
        for ($i = 0; $i < PublicCatalog::PER_PAGE + 1; $i++) {
            // The factory's made-up words run out of unique ones.
            fake()->unique(true);
            $this->publicPiece(['title' => "Piece {$i}"]);
        }

        $this->assertSame(self::SITE.'/gallery', $this->headOf($this->get('/gallery?theme=blue-hour'))['canonical']);
        $this->assertSame(self::SITE.'/gallery?page=2', $this->headOf($this->get('/gallery?page=2'))['canonical']);
    }

    public function test_a_site_with_no_public_piece_has_no_share_picture(): void
    {
        $head = $this->headOf($this->get('/')->assertOk());

        $this->assertArrayNotHasKey('og:image', $head);
        $this->assertArrayNotHasKey('twitter:image', $head);
        $this->assertSame('summary', $head['twitter:card']);
        $this->assertSame(self::SITE.'/', $head['canonical']);
    }

    public function test_not_found_is_never_listed_and_has_no_address_or_picture(): void
    {
        $this->publicPiece(['is_featured' => true]);

        foreach (['/no-such-page', '/artwork/never-existed', '/gallery?subject=nope', '/contact'] as $address) {
            $head = $this->headOf($this->get($address)->assertNotFound());

            $this->assertSame('noindex, nofollow', $head['robots'], $address);
            $this->assertArrayNotHasKey('canonical', $head, $address);
            $this->assertArrayNotHasKey('og:url', $head, $address);
            $this->assertArrayNotHasKey('og:image', $head, $address);
        }
    }

    public function test_the_studio_and_sign_in_pages_get_no_public_head_tags(): void
    {
        $html = (string) $this->get('/login')->assertOk()->getContent();

        $this->assertStringNotContainsString('og:', $html);
        $this->assertStringNotContainsString('rel="canonical"', $html);
    }

    /**
     * Where pages are not rendered on the server (the host), a browser
     * without scripts gets no page: it is told so, and the head is whole.
     * Where the server did render the page, there is nothing to say.
     */
    public function test_without_server_rendering_the_first_response_says_that_the_site_needs_javascript(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron']);
        $notice = 'This site needs JavaScript to show its pages.';

        foreach (['/', '/gallery', '/artwork/'.$piece->slug, '/no-such-page', '/login'] as $address) {
            $html = (string) $this->get($address)->getContent();

            $this->assertSame(1, preg_match('#<noscript>\s*<p[^>]*>(.*?)</p>\s*</noscript>#s', $html, $match), $address);
            $this->assertStringContainsString($notice, $match[1], $address);
            $this->assertLessThan(strpos($html, '<div id="app">'), strpos($html, '<noscript>'), 'before the empty page');
        }

        $head = $this->headOf($this->get('/artwork/'.$piece->slug));
        $this->assertSame('Heron · Cornelia Hull', $head['title']);
        $this->assertArrayHasKey('description', $head);
        $this->assertArrayHasKey('og:image', $head);

        $this->app->bind(Gateway::class, fn () => new class implements Gateway
        {
            public function dispatch(array $page): SsrResponse
            {
                return new SsrResponse('<title>Rendered</title>', '<div id="app">Rendered on the server</div>');
            }
        });

        $rendered = (string) $this->get('/gallery')->assertOk()->getContent();
        $this->assertStringContainsString('Rendered on the server', $rendered);
        $this->assertStringNotContainsString('<noscript>', $rendered);
    }

    public function test_the_head_is_not_worked_out_for_a_partial_reload_that_does_not_ask_for_it(): void
    {
        $this->publicPiece();
        $version = $this->get('/gallery')->viewData('page')['version'];

        $this->get('/gallery', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
            'X-Inertia-Partial-Component' => 'site/gallery',
            'X-Inertia-Partial-Data' => 'pieces,pagination',
        ])->assertOk()->assertJsonMissingPath('props.meta');
    }

    // The switch ---------------------------------------------------------------

    public function test_with_indexing_off_every_page_says_noindex_and_robots_turns_everyone_away(): void
    {
        config(['site.allow_indexing' => false]);
        $piece = $this->publicPiece();
        $this->publish('about');

        foreach (['/', '/gallery', '/artwork/'.$piece->slug, '/about'] as $address) {
            $this->assertSame('noindex, nofollow', $this->headOf($this->get($address)->assertOk())['robots'], $address);
        }

        $this->get('/robots.txt')->assertOk()->assertContent("User-agent: *\nDisallow: /\n");
    }

    public function test_indexing_is_on_only_in_production_unless_set(): void
    {
        $config = (string) file_get_contents(config_path('site.php'));

        // On by default only on the production target, which runs as production (D-271).
        $this->assertStringContainsString("'allow_indexing' => (bool) env('SITE_ALLOW_INDEXING', env('APP_ENV', 'production') === 'production' && env('SITE_TARGET') === 'production')", $config);
        // This test run is not production and sets nothing.
        $this->assertFalse((bool) (require config_path('site.php'))['allow_indexing']);
    }

    // robots.txt -----------------------------------------------------------------

    public function test_robots_allows_the_site_keeps_crawlers_out_of_the_studio_and_names_the_sitemap(): void
    {
        $response = $this->get('/robots.txt')->assertOk();

        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $lines = explode("\n", trim((string) $response->getContent()));

        $this->assertSame('User-agent: *', $lines[0]);
        $this->assertContains('Disallow: /studio', $lines);
        $this->assertContains('Disallow: /login', $lines);
        $this->assertContains('Disallow: /forgot-password', $lines);
        $this->assertContains('Disallow: /reset-password', $lines);
        $this->assertContains('Disallow: /two-factor-challenge', $lines);
        $this->assertContains('Disallow: /invitation', $lines);
        $this->assertContains('Disallow: /set-up', $lines);
        $this->assertNotContains('Disallow: /', $lines);
        $this->assertNotContains('Disallow: /gallery', $lines);
        $this->assertNotContains('Disallow: /artwork', $lines);
        $this->assertSame('Sitemap: '.self::SITE.'/sitemap.xml', end($lines));
    }

    public function test_no_file_stands_in_front_of_the_robots_route(): void
    {
        $this->assertFileDoesNotExist(public_path('robots.txt'));
        $this->assertFileDoesNotExist(public_path('sitemap.xml'));
    }

    public function test_robots_and_the_sitemap_start_no_session_and_set_no_cookie(): void
    {
        foreach (['/robots.txt', '/sitemap.xml'] as $address) {
            $response = $this->get($address)->assertOk();

            $this->assertSame([], $response->headers->getCookies(), $address);
        }

        $this->assertSame(0, DB::table('sessions')->count());
    }

    // The sitemap -------------------------------------------------------------------

    /**
     * @return list<string>
     */
    private function sitemap(): array
    {
        $response = $this->get('/sitemap.xml')->assertOk();
        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));

        $xml = simplexml_load_string($response->streamedContent());
        $this->assertNotFalse($xml, 'the sitemap is well-formed XML');
        $this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $xml->getNamespaces()['']);

        $addresses = [];

        foreach ($xml->url as $url) {
            $this->assertSame(['loc'], array_keys((array) $url), 'an entry has an address and nothing else (no lastmod)');
            $addresses[] = (string) $url->loc;
        }

        return $addresses;
    }

    public function test_an_empty_site_lists_home_and_the_gallery(): void
    {
        $this->assertSame([self::SITE.'/', self::SITE.'/gallery'], $this->sitemap());
    }

    public function test_the_sitemap_lists_public_pieces_and_published_pages_and_nothing_else(): void
    {
        $stones = ['category_id' => $this->collection('stones')->id];
        $public = $this->publicPiece(['title' => 'Public heron'], subjects: ['wildlife']);

        $draft = Artwork::factory()->create([...$stones, 'title' => 'Draft otter']);
        $this->photoOf($draft);
        $draft->forceFill(['slug' => 'draft-otter'])->saveQuietly();
        $archived = Artwork::factory()->archived()->create([...$stones, 'title' => 'Hidden hedgehog']);
        $this->photoOf($archived);
        $unpublished = Artwork::factory()->published()->create([...$stones, 'title' => 'Taken off']);
        $this->photoOf($unpublished);
        $unpublished->unpublish();
        $trashed = Artwork::factory()->published()->create([...$stones, 'title' => 'Trashed teacup']);
        $this->photoOf($trashed);
        $trashed->delete();
        $noPhoto = Artwork::factory()->published()->create([...$stones, 'title' => 'No photo']);
        $onlyStaged = Artwork::factory()->published()->create([...$stones, 'title' => 'Only staged']);
        $this->photoOf($onlyStaged, attributes: ['state' => PhotoState::Staged]);

        $this->publish('about');
        $workshops = Page::factory()->published()->create(['title' => 'Workshops']);
        Page::factory()->create(['title' => 'Draft page']);
        $trashedPage = Page::factory()->published()->create(['title' => 'Old news']);
        $trashedPage->delete();
        $hiddenPage = Page::factory()->published()->create(['title' => 'Was there']);
        $hiddenPage->unpublish();
        // A page stored with an address that belongs to the site is never served, so never listed.
        $reserved = Page::factory()->published()->create(['title' => 'Imposter']);
        DB::table('pages')->where('id', $reserved->id)->update(['slug' => 'studio']);

        $this->assertEqualsCanonicalizing([
            self::SITE.'/',
            self::SITE.'/gallery',
            self::SITE.'/about',
            self::SITE.'/'.$workshops->slug,
            self::SITE.'/artwork/'.$public->slug,
        ], $addresses = $this->sitemap());

        // Every address listed is a page that is there.
        foreach ($addresses as $address) {
            $this->get(substr($address, strlen(self::SITE)))->assertOk();
        }

        // Contact is listed once it is on the site.
        $this->publish('contact');
        $this->assertContains(self::SITE.'/contact', $this->sitemap());

        // No filter of the gallery, no studio address.
        foreach ($this->sitemap() as $address) {
            $this->assertStringNotContainsString('?', $address);
            $this->assertStringNotContainsString('/studio', $address);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function waysOffTheSite(): array
    {
        return [
            'taken off the site' => ['unpublish'],
            'hidden' => ['archive'],
            'moved to the trash' => ['delete'],
            'its only photograph removed' => ['remove photo'],
        ];
    }

    #[DataProvider('waysOffTheSite')]
    public function test_a_piece_leaves_the_sitemap_the_moment_it_leaves_the_site(string $how): void
    {
        $piece = $this->publicPiece();
        $address = self::SITE.'/artwork/'.$piece->slug;
        $this->assertContains($address, $this->sitemap());

        match ($how) {
            'unpublish' => $piece->unpublish(),
            'archive' => $piece->archive(),
            'delete' => $piece->delete(),
            'remove photo' => $piece->photographs()->firstOrFail()->delete(),
        };

        $this->assertNotContains($address, $this->sitemap());
    }

    public function test_the_sitemap_says_nothing_about_when_anything_was_changed(): void
    {
        $piece = $this->publicPiece();
        $before = $this->get('/sitemap.xml')->streamedContent();

        // A private change to a piece that is on the site.
        $this->travel(3)->days();
        $piece->forceFill(['private_note' => 'A note to myself'])->save();
        $this->photoOf($piece, attributes: ['state' => PhotoState::Staged]);

        $this->assertSame($before, $this->get('/sitemap.xml')->streamedContent());
        $this->assertStringNotContainsString('lastmod', $before);
    }

    public function test_a_few_hundred_pieces_are_all_listed_once_in_a_handful_of_queries(): void
    {
        for ($i = 0; $i < 450; $i++) {
            // The factory's made-up words run out of unique ones.
            fake()->unique(true);
            $this->publicPiece(['title' => "Piece {$i}"]);
        }

        DB::enableQueryLog();
        $addresses = $this->sitemap();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(452, $addresses);
        $this->assertCount(452, array_unique($addresses));
        $this->assertLessThanOrEqual(6, $queries, 'read a chunk at a time, not a piece at a time');
    }

    public function test_addresses_are_escaped_for_xml(): void
    {
        config(['app.url' => 'https://example.test/a&b']);

        $this->assertStringContainsString('<loc>https://example.test/a&amp;b/</loc>', $this->get('/sitemap.xml')->streamedContent());
    }

    public function test_addresses_come_from_the_configured_site_never_from_the_request(): void
    {
        $this->publicPiece();

        $sitemap = $this->withHeader('Host', 'evil.example')->get('/sitemap.xml')->streamedContent();
        $this->assertStringNotContainsString('evil.example', $sitemap);
        $this->assertStringNotContainsString('evil.example', (string) $this->withHeader('Host', 'evil.example')->get('/robots.txt')->getContent());

        $head = $this->headOf($this->withHeader('Host', 'evil.example')->get('/gallery'));
        $this->assertSame(self::SITE.'/gallery', $head['canonical']);
        $this->assertStringNotContainsString('evil.example', $head['og:url']);
    }

    public function test_search_engines_absolute_leaves_complete_addresses_alone(): void
    {
        $this->assertSame(self::SITE.'/gallery', SearchEngines::absolute('/gallery'));
        $this->assertSame(self::SITE.'/', SearchEngines::absolute('/'));
        $this->assertSame('https://cdn.example.test/a.webp', SearchEngines::absolute('https://cdn.example.test/a.webp'));
    }

    public function test_inertia_visits_carry_the_same_head_values_as_props(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron']);
        $piece->photographs()->firstOrFail()->forceFill(['alt_text' => ''])->saveQuietly();

        $this->get('/artwork/'.$piece->slug)->assertInertia(fn (Assert $page) => $page
            ->where('meta.canonical', self::SITE.'/artwork/'.$piece->slug)
            ->where('meta.image.width', 1200)
            ->where('meta.image.height', 800)
            ->where('meta.image.alt', 'Heron')
            ->missing('meta.robots')
        );
    }
}
