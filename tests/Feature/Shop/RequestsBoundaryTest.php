<?php

namespace Tests\Feature\Shop;

use App\Enums\SeriesOrderMode;
use App\Enums\SettingKey;
use App\Http\Controllers\Shop\OrderController;
use App\Models\Order;
use App\Models\Page;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Models\Series;
use App\Models\User;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\MakesSeries;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Site\MakesPublicPieces;
use Tests\Support\Site\WithoutBuiltFiles;
use Tests\TestCase;

/**
 * The public boundary for requests and quotes (work package 7): nothing
 * anyone asked for, nothing Cornelia quoted and nothing about who asked
 * reaches any public response, signed in or not, except the two pages
 * whose address is itself the secret. Those are never cached, indexed or
 * passed on, and search engines are told to keep out of both.
 */
class RequestsBoundaryTest extends TestCase
{
    use MakesPublicPieces;
    use MakesRequests;
    use MakesSeries;
    use RefreshDatabase;
    use RunsTheShop;
    use WithoutBuiltFiles;

    /** @var array<string, string> */
    private array $markers = [];

    private Series $series;

    private PieceRequest $paidRequest;

    private PieceRequest $openRequest;

    private Quote $openQuote;

    private Quote $paidQuote;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        Notification::fake();
        $this->openTheShop();
        app(SiteSettings::class)->set(SettingKey::CommissionsEnabled, true);
        Page::query()->where('slug', 'contact')->firstOrFail()->publish();

        $this->series = $this->publicSeries(['title' => 'Farmyard Animals', 'order_mode' => SeriesOrderMode::ApprovedFirst]);
        $style = $this->styleOf($this->series, 'Sheep');

        // A series request with a quote that can be paid, and a draft of another.
        $this->openRequest = $this->seriesRequest($this->series, [
            'series_style_id' => $style->id, 'name' => 'SERIESASKERMARKER Person', 'email' => 'series-asker-marker@example.test', 'message' => 'SERIESMESSAGEMARKER',
        ]);
        DB::table('requests')->where('id', $this->openRequest->id)->update(['private_notes' => 'PRIVATENOTEMARKER']);
        $this->openQuote = $this->sentQuote($this->openRequest, [
            'title' => 'OPENQUOTETITLEMARKER', 'description' => 'OPENQUOTEDESCRIPTIONMARKER', 'conditions' => 'OPENQUOTECONDITIONSMARKER', 'lead_time' => 'OPENQUOTELEADTIMEMARKER', 'price' => '4321.09',
        ]);
        $this->draftFor($this->openRequest, ['title' => 'DRAFTTITLEMARKER', 'price' => '8765.43']);

        // A commission that was quoted and paid.
        $this->paidRequest = $this->commissionRequest([
            'name' => 'COMMISSIONASKERMARKER Person', 'email' => 'commission-asker-marker@example.test', 'message' => 'COMMISSIONMESSAGEMARKER',
            'answers' => ['piece' => 'A painted stone', 'subject' => 'SUBJECTMARKER', 'occasion' => 'OCCASIONMARKER'],
        ]);
        $this->paidQuote = $this->sentQuote($this->paidRequest, ['title' => 'PAIDQUOTETITLEMARKER', 'description' => 'PAIDQUOTEDESCRIPTIONMARKER', 'price' => '5678.12']);
        $this->order = $this->payQuote($this->paidQuote);

        // One declined with her words.
        $declined = $this->commissionRequest(['name' => 'DECLINEDASKERMARKER', 'email' => 'declined-marker@example.test', 'message' => 'DECLINEDMESSAGEMARKER']);
        $this->actingAs(User::factory()->owner()->create())->post("/studio/requests/{$declined->id}/decline", ['message' => 'DECLINENOTEMARKER']);
        auth()->logout();

        $this->markers = [
            'a requester\'s name' => 'SERIESASKERMARKER',
            'a requester\'s email' => 'series-asker-marker',
            'what a requester wrote' => 'SERIESMESSAGEMARKER',
            'the private note' => 'PRIVATENOTEMARKER',
            'a quote\'s title' => 'OPENQUOTETITLEMARKER',
            'a quote\'s description' => 'OPENQUOTEDESCRIPTIONMARKER',
            'a quote\'s conditions' => 'OPENQUOTECONDITIONSMARKER',
            'a quote\'s lead time' => 'OPENQUOTELEADTIMEMARKER',
            'a quote\'s price' => '4,321',
            'a draft\'s title' => 'DRAFTTITLEMARKER',
            'a draft\'s price' => '8,765',
            'the commission requester' => 'COMMISSIONASKERMARKER',
            'the commission requester\'s email' => 'commission-asker-marker',
            'the commission message' => 'COMMISSIONMESSAGEMARKER',
            'a commission answer' => 'SUBJECTMARKER',
            'another commission answer' => 'OCCASIONMARKER',
            'the paid quote\'s title' => 'PAIDQUOTETITLEMARKER',
            'the paid quote\'s description' => 'PAIDQUOTEDESCRIPTIONMARKER',
            'the paid quote\'s price' => '5,678',
            'the declined requester' => 'DECLINEDASKERMARKER',
            'the declined message' => 'DECLINEDMESSAGEMARKER',
            'the decline note' => 'DECLINENOTEMARKER',
            'a request\'s address' => $this->openRequest->public_token,
            'the other request\'s address' => $this->paidRequest->public_token,
            'a quote\'s address' => $this->quoteTokens[$this->openQuote->id],
            'the paid quote\'s address' => $this->quoteTokens[$this->paidQuote->id],
            'a quote\'s token hash' => $this->openQuote->token_hash,
            'the order\'s address' => $this->order->public_token,
            'the order\'s number' => $this->order->number,
        ];
    }

    /**
     * Every public address that is not itself a secret.
     *
     * @return list<string>
     */
    private function addresses(): array
    {
        return [
            '/',
            '/gallery',
            '/made-to-order',
            '/made-to-order/'.$this->series->slug,
            '/made-to-order/'.$this->series->slug.'?style=sheep',
            '/made-to-order/'.$this->series->slug.'/request',
            '/made-to-order/'.$this->series->slug.'/request?style=sheep',
            '/commissions',
            '/contact',
            '/contact?series='.$this->series->slug,
            '/cart',
            '/checkout',
            '/robots.txt',
            '/sitemap.xml',
            '/no-such-page',
            '/request/'.str_repeat('a', 64),
            '/quote/'.str_repeat('a', 64),
            '/order/'.str_repeat('a', 64),
            '/request',
            '/quote',
            '/request/'.$this->openRequest->id,
            '/quote/'.$this->openQuote->id,
        ];
    }

    public function test_nothing_of_any_request_or_quote_reaches_a_public_page_signed_in_or_not(): void
    {
        $owner = User::factory()->owner()->create();

        foreach ([null, $owner] as $viewer) {
            foreach ($this->addresses() as $address) {
                $response = ($viewer !== null ? $this->actingAs($viewer) : $this)->followingRedirects()->get($address);
                $body = $this->everythingIn($response);

                foreach ($this->markers as $what => $marker) {
                    $this->assertNotSame('', $marker, $what);
                    $this->assertStringNotContainsString($marker, $body, ucfirst($what)." appears on {$address}".($viewer ? ' (signed in)' : ''));
                }
            }
        }
    }

    /** The response's whole body, and its page data unescaped where it is a page. */
    private function everythingIn(TestResponse $response): string
    {
        if ($response->baseResponse instanceof StreamedResponse) {
            return $response->streamedContent();
        }

        $body = (string) $response->getContent();

        return str_contains($body, 'data-page')
            ? $body."\n".json_encode($response->viewData('page'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : $body;
    }

    public function test_each_secret_page_shows_only_its_own_request_or_quote(): void
    {
        $pages = [
            '/request/'.$this->openRequest->public_token => ['SERIESMESSAGEMARKER'],
            '/request/'.$this->paidRequest->public_token => ['COMMISSIONMESSAGEMARKER', 'SUBJECTMARKER', 'OCCASIONMARKER', $this->order->public_token],
            '/quote/'.$this->quoteTokens[$this->openQuote->id] => ['OPENQUOTETITLEMARKER', 'OPENQUOTEDESCRIPTIONMARKER', 'OPENQUOTECONDITIONSMARKER', 'OPENQUOTELEADTIMEMARKER', '4,321'],
            '/quote/'.$this->quoteTokens[$this->paidQuote->id] => ['PAIDQUOTETITLEMARKER', 'PAIDQUOTEDESCRIPTIONMARKER', '5,678', $this->order->public_token],
        ];

        foreach ($pages as $address => $own) {
            $response = $this->get($address)->assertOk();
            $body = (string) json_encode($response->viewData('page'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $token = basename($address);

            foreach ($own as $marker) {
                $this->assertStringContainsString($marker, $body, "{$address} shows its own");
            }

            foreach ($this->markers as $what => $marker) {
                if (in_array($marker, $own, true) || $marker === $token) {
                    continue;
                }

                $this->assertStringNotContainsString($marker, $body, ucfirst($what)." appears on {$address}");
            }

            // Never who asked: not the name, not the address, on any of them.
            $this->assertStringNotContainsString('@example.test', $body);
            $this->assertNull($response->viewData('page')['props']['auth']['user']);

            foreach (OrderController::HEADERS as $name => $value) {
                $this->assertSame($value, $response->headers->get($name), "{$address}: {$name}");
            }

            $this->assertStringContainsString('noindex', (string) $response->getContent());
        }
    }

    public function test_search_engines_are_kept_out_of_both_and_neither_is_ever_listed(): void
    {
        config(['site.allow_indexing' => true]);
        $robots = (string) $this->get('/robots.txt')->assertOk()->getContent();

        $this->assertStringContainsString("Disallow: /quote\n", $robots);
        $this->assertStringContainsString("Disallow: /request\n", $robots);

        $sitemap = $this->get('/sitemap.xml')->assertOk()->streamedContent();

        $this->assertStringNotContainsString('/quote', $sitemap);
        $this->assertStringNotContainsString('/request', $sitemap, 'not even a series\' request form');
        $this->assertStringContainsString('/commissions</loc>', $sitemap);

        app(SiteSettings::class)->set(SettingKey::CommissionsEnabled, false);
        $this->assertStringNotContainsString('/commissions', $this->get('/sitemap.xml')->streamedContent());
    }

    public function test_the_secret_pages_send_no_field_named_like_a_record_number_or_a_token(): void
    {
        foreach (['/request/'.$this->openRequest->public_token, '/quote/'.$this->quoteTokens[$this->openQuote->id], '/commissions', '/made-to-order/'.$this->series->slug.'/request'] as $address) {
            $props = $this->get($address)->assertOk()->viewData('page')['props'];
            $keys = [];
            array_walk_recursive($props, function ($value, $key) use (&$keys): void {
                $keys[] = (string) $key;
            });

            foreach ($keys as $key) {
                $this->assertDoesNotMatchRegularExpression('/(^|_)(id|ids|key|token)$|[a-z](Id|Ids|Token)$/', $key, "{$address} sends a field named like a record number or a token: {$key}");
                $this->assertNotContains($key, ['request_id', 'series_id', 'price_cents', 'shipping_cents', 'token_hash', 'public_token', 'private_notes', 'draft', 'created_at', 'updated_at'], "{$address} sends a model field: {$key}");
            }
        }
    }
}
