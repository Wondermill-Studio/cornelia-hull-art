<?php

namespace Tests\Feature\Site;

use App\Site\HeroScenery;
use App\Support\Themes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\Response as SsrResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Shop\MakesSeries;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * The hero painting is asked for in the first response of the pages that
 * open on it, and of no other (the design audit's AU-32). That the list
 * of pages is the list of pages that draw the painting is checked in the
 * browser (tests/Browser/site-scenery-preload.spec.ts).
 */
class HeroSceneryPreloadTest extends TestCase
{
    use MakesPublicPieces;
    use MakesSeries;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        // As on the host, where pages are not rendered on the server. (With
        // the Vite dev server running, React would write links of its own.)
        config(['inertia.ssr.enabled' => false]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<string>
     */
    private static function preloads(TestResponse $response): array
    {
        preg_match_all('/<link rel="preload" as="image"[^>]*>/', (string) $response->getContent(), $found);

        return $found[0];
    }

    public function test_the_pages_that_open_on_the_painting_ask_for_it_once(): void
    {
        $this->publicSeries(['title' => 'A Series']);

        foreach (['/' => 'site/home', '/gallery' => 'site/gallery', '/made-to-order' => 'site/made-to-order', '/styleguide/home' => 'site/styleguide-home'] as $address => $component) {
            $response = $this->get($address)->assertOk();

            $this->assertSame($component, $response->viewData('page')['component']);
            $this->assertSame(
                ['<link rel="preload" as="image" type="image/webp" href="'.asset('themes/morning-mist/hero.webp').'" fetchpriority="high">'],
                self::preloads($response),
                $address,
            );
        }
    }

    public function test_the_address_is_the_one_the_page_draws_the_painting_from(): void
    {
        $response = $this->get('/')->assertOk();

        $this->assertSame(
            $response->viewData('page')['props']['theme']['assetBase'].'/'.HeroScenery::FILE,
            asset('themes/morning-mist/hero.webp'),
        );
    }

    public function test_it_is_the_painting_of_the_look_the_visitor_chose(): void
    {
        $response = $this->withUnencryptedCookie(Themes::COOKIE, 'blue-hour')->get('/gallery')->assertOk();

        $this->assertSame(1, count(self::preloads($response)));
        $this->assertStringContainsString('href="'.asset('themes/blue-hour/hero.webp').'"', self::preloads($response)[0]);
    }

    public function test_a_page_that_does_not_open_on_the_painting_asks_for_none(): void
    {
        $piece = $this->publicPiece(['title' => 'A Piece']);

        foreach (['/artwork/'.$piece->slug, '/made-to-order', '/no-such-page', '/styleguide', '/login'] as $address) {
            $response = $this->get($address);

            $this->assertContains($response->getStatusCode(), [200, 404], $address);
            $this->assertSame([], self::preloads($response), $address);
        }
    }

    /**
     * A page rendered on the server (the development site) has the picture
     * in its response, and React writes the link for it: the template adds
     * no second one.
     */
    public function test_a_page_rendered_on_the_server_is_not_given_a_second_link(): void
    {
        config(['inertia.ssr.enabled' => true]);
        $reacts = '<link rel="preload" as="image" href="'.asset('themes/morning-mist/hero.webp').'"/>';

        $this->app->bind(Gateway::class, fn () => new class($reacts) implements Gateway
        {
            public function __construct(private string $head) {}

            public function dispatch(array $page): SsrResponse
            {
                return new SsrResponse($this->head, '<div id="app">Rendered on the server</div>');
            }
        });

        $response = $this->get('/')->assertOk();

        $this->assertStringContainsString('Rendered on the server', (string) $response->getContent());
        $this->assertSame([$reacts], self::preloads($response));
    }

    public function test_only_pages_with_a_theme_and_a_place_in_the_list_are_given_an_address(): void
    {
        $theme = app(Themes::class)->find('rose-dawn');

        $this->assertSame(asset('themes/rose-dawn/hero.webp'), HeroScenery::preload($theme, 'site/home'));
        $this->assertNull(HeroScenery::preload($theme, 'site/contact'));
        $this->assertNull(HeroScenery::preload(null, 'site/home'));
        $this->assertNull(HeroScenery::preload($theme, null));
    }
}
