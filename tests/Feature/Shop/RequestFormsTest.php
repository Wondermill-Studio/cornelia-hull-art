<?php

namespace Tests\Feature\Shop;

use App\Enums\RequestKind;
use App\Enums\RequestState;
use App\Enums\SeriesOrderMode;
use App\Enums\SettingKey;
use App\Http\Controllers\Shop\OrderController;
use App\Inquiries\InquiryStamp;
use App\Inquiries\ReceiveInquiry;
use App\Models\Inquiry;
use App\Models\Page;
use App\Models\PieceRequest;
use App\Models\RequestEmail;
use App\Models\Series;
use App\Notifications\Shop\Requests\NewRequest;
use App\Notifications\Shop\Requests\RequestReceived;
use App\Security\MailAllowance;
use App\Shop\Orders\OrderEmails;
use App\Shop\Requests\RequestText;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\MakesSeries;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Site\MakesPublicPieces;
use Tests\Support\Site\WithoutBuiltFiles;
use Tests\TestCase;

/**
 * The two public request forms (work package 7, part A): a piece from a
 * series that Cornelia agrees first, and a commission. What is accepted
 * and stored, when each form exists, the Contact form's protections, the
 * two emails, and the requester's own page. Nothing here is priced or
 * paid.
 */
class RequestFormsTest extends TestCase
{
    use MakesPublicPieces;
    use MakesRequests;
    use MakesSeries;
    use RefreshDatabase;
    use RunsTheShop;
    use WithoutBuiltFiles;

    private const CONTACT_EMAIL = 'studio-inbox@example.test';

    private Series $series;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        Notification::fake();
        $this->openTheShop();
        app(SiteSettings::class)->setMany([
            SettingKey::ContactEmail->value => self::CONTACT_EMAIL,
            SettingKey::CommissionsEnabled->value => true,
        ]);
        $this->travelTo(now()->startOfSecond());

        $this->series = $this->publicSeries(['title' => 'Farmyard Animals', 'order_mode' => SeriesOrderMode::ApprovedFirst, 'base_price_cents' => 8500], publish: false);
        $this->styleOf($this->series, 'Sheep');
        $this->styleOf($this->series, 'Pig', addsCents: 500);
        $this->series->publish();
        $this->series->refresh();
    }

    private function stamp(int $secondsAgo = 60): string
    {
        return InquiryStamp::issue(now()->subSeconds($secondsAgo));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function askForOne(array $overrides = [], string $from = '203.0.113.7'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $from])->post('/made-to-order/'.$this->series->slug.'/request', [
            'style' => 'sheep',
            'quantity' => '2',
            'message' => 'With black faces, please.',
            'name' => 'Sam Seriesasker',
            'email' => 'sam@example.test',
            'within_us' => '1',
            'topic' => '',
            'started' => $this->stamp(),
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function askForACommission(array $overrides = [], string $from = '203.0.113.8'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $from])->post('/commissions', [
            'piece' => 'stone',
            'subject' => 'A heron',
            'size' => 'small',
            'occasion' => 'My mother’s birthday',
            'needed_by' => now()->addMonths(2)->toDateString(),
            'budget' => '100-250',
            'message' => "A heron on a flat river stone.\nShe watches them every morning.",
            'name' => 'Rita Requester',
            'email' => 'rita@example.test',
            'within_us' => '1',
            'topic' => '',
            'started' => $this->stamp(),
            ...$overrides,
        ]);
    }

    // A piece from a series ---------------------------------------------------

    public function test_a_series_agreed_first_has_a_request_form_and_its_page_leads_there(): void
    {
        $this->assertSame('/made-to-order/farmyard-animals/request?style=sheep', $this->seriesPage($this->series, 'sheep')['requestHref']);
        $this->assertSame('/made-to-order/farmyard-animals/request', $this->seriesPage($this->series)['requestHref']);

        $this->get('/made-to-order/farmyard-animals/request?style=sheep')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/series-request')
            ->where('series.title', 'Farmyard Animals')
            ->where('styles', [['value' => 'sheep', 'label' => 'Sheep'], ['value' => 'pig', 'label' => 'Pig']])
            ->where('form.action', '/made-to-order/farmyard-animals/request')
            ->where('form.style', 'sheep')
            ->where('form.quantityMax', 5)
            ->where('form.limits', ['name' => 100, 'email' => 254, 'message' => 1500])
            ->where('form.sent', false)
            ->where('form.requestHref', null)
        );
    }

    public function test_the_request_form_is_not_there_for_a_series_bought_directly_a_hidden_one_or_with_the_shop_off(): void
    {
        $direct = $this->publicSeries(['title' => 'Bought Directly']);
        $hidden = $this->publicSeries(['title' => 'Hidden One', 'order_mode' => SeriesOrderMode::ApprovedFirst], publish: false);

        foreach ([$direct->slug, $hidden->slug, 'no-such-series'] as $slug) {
            $this->get("/made-to-order/{$slug}/request")->assertNotFound();
            $this->post("/made-to-order/{$slug}/request", ['name' => 'A', 'email' => 'a@example.test', 'quantity' => 1, 'within_us' => 1, 'started' => $this->stamp()])->assertNotFound();
        }

        $this->assertNull($this->seriesPage($direct)['requestHref']);

        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        $this->get('/made-to-order/farmyard-animals/request')->assertNotFound();
        $this->askForOne()->assertNotFound();
        $this->assertNull($this->seriesPage($this->series)['requestHref']);
        $this->assertSame(0, PieceRequest::query()->count());
    }

    /**
     * Design audit AU-53: with the shop off a series' page has nothing to
     * buy and nothing to ask for, so it leads to the Contact page, as a
     * piece's page does. With the shop on it has its own way.
     */
    public function test_with_the_shop_off_a_series_page_leads_to_the_contact_page_while_that_is_on_the_site(): void
    {
        $direct = $this->publicSeries(['title' => 'Bought Directly']);

        foreach ([$this->series, $direct] as $series) {
            $this->assertNull($this->seriesPage($series)['askHref'], 'with the shop on');
        }

        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        // Only while the Contact page is on the site.
        $this->assertNull($this->seriesPage($this->series)['askHref']);

        $contact = Page::query()->where('slug', 'contact')->firstOrFail();
        $contact->forceFill(['body' => '<p>Write to me.</p>'])->save();
        $contact->publish();

        foreach ([$this->series, $direct] as $series) {
            $this->assertSame('/contact', $this->seriesPage($series)['askHref']);
        }

        // And never beside the shop's own ways.
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, true);
        $this->assertNull($this->seriesPage($this->series)['askHref']);
    }

    public function test_a_request_for_a_piece_from_a_series_is_stored_as_asked_and_both_emails_go(): void
    {
        $this->askForOne()->assertRedirect('/made-to-order/farmyard-animals/request?style=sheep')->assertSessionHasNoErrors();

        $request = PieceRequest::query()->sole();
        $this->assertSame(RequestKind::Series, $request->kind);
        $this->assertSame(RequestState::Waiting, $request->state);
        $this->assertSame($this->series->id, $request->series_id);
        $this->assertSame(2, $request->quantity);
        $this->assertSame(['series' => 'Farmyard Animals', 'style' => 'Sheep', 'price_cents' => 8500, 'lead_time' => 'About three weeks'], $request->chosen);
        $this->assertSame('With black faces, please.', $request->message);
        $this->assertSame('Sam Seriesasker', $request->name);
        $this->assertSame('sam@example.test', $request->email);
        $this->assertSame(64, strlen($request->public_token));
        $this->assertNull($request->draft);
        $this->assertSame(0, $request->quotes()->count(), 'a request is not a quote');
        $this->assertSame(0, Inquiry::query()->count(), 'nor a Contact message');
        $this->assertDatabaseCount('orders', 0);

        Notification::assertSentTo($request, RequestReceived::class);
        Notification::assertSentTo(new AnonymousNotifiable, NewRequest::class, fn (NewRequest $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === self::CONTACT_EMAIL);
        Notification::assertCount(2);
        $this->assertSame(
            ['new-request:'.$request->id => OrderEmails::SENT, 'received:'.$request->id => OrderEmails::SENT],
            RequestEmail::query()->orderBy('marker')->pluck('outcome', 'marker')->all(),
        );

        // The page she is sent back to thanks her, once, and gives the way to her request's own page.
        $this->get('/made-to-order/farmyard-animals/request?style=sheep')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('form.sent', true)
            ->where('form.requestHref', '/request/'.$request->public_token)
        );
        $this->get('/made-to-order/farmyard-animals/request')->assertInertia(fn (Assert $page) => $page->where('form.sent', false)->where('form.requestHref', null));
    }

    public function test_a_style_is_optional_but_one_not_offered_is_refused_and_so_is_asking_for_too_many(): void
    {
        $this->askForOne(['style' => '', 'message' => ''])->assertSessionHasNoErrors();
        $request = PieceRequest::query()->sole();
        $this->assertNull($request->series_style_id);
        $this->assertNull($request->message);
        $this->assertArrayNotHasKey('style', $request->chosen);

        $this->askForOne(['style' => 'goat'])->assertSessionHasErrors(['style' => 'That style is no longer offered. Please choose again.']);

        foreach (['0', '6', 'two', ''] as $quantity) {
            $this->askForOne(['quantity' => $quantity])->assertSessionHasErrors('quantity');
        }

        $this->askForOne(['within_us' => ''])->assertSessionHasErrors('within_us');
        $this->assertSame(1, PieceRequest::query()->count());
    }

    // A commission --------------------------------------------------------------

    public function test_the_commissions_page_and_its_form_exist_only_while_commission_requests_are_taken(): void
    {
        $this->get('/commissions')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/commissions')
            ->where('title', 'Commissions')
            ->where('page', null)
            ->where('form.action', '/commissions')
            ->where('form.pieces.0', ['value' => 'stone', 'label' => 'A painted stone'])
            ->where('form.limits', ['name' => 100, 'email' => 254, 'message' => 3000, 'short' => 200])
            ->where('form.sent', false)
        );
        $this->assertContains('/commissions', array_column($this->get('/')->viewData('page')['props']['site']['nav'], 'href'));

        // It does not need the shop: a commission is talked over long before anything is paid.
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);
        $this->get('/commissions')->assertOk();
        $this->askForACommission()->assertSessionHasNoErrors();
        $this->assertSame(1, PieceRequest::query()->count());

        app(SiteSettings::class)->set(SettingKey::CommissionsEnabled, false);

        $this->get('/commissions')->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('site/not-found'));
        $this->askForACommission()->assertNotFound();
        // A form that would be refused is "not found" too.
        $this->askForACommission(['email' => 'nonsense'])->assertNotFound();
        $this->assertNotContains('/commissions', array_column($this->get('/')->viewData('page')['props']['site']['nav'], 'href'));
        $this->assertSame(1, PieceRequest::query()->count());
    }

    public function test_commission_requests_are_off_until_she_turns_them_on(): void
    {
        $this->assertSame('0', SettingKey::CommissionsEnabled->default());
    }

    public function test_her_own_words_lead_the_commissions_page_once_they_are_on_the_site(): void
    {
        $page = Page::query()->where('slug', 'commissions')->firstOrFail();
        $page->forceFill(['title' => 'Commissions', 'intro' => 'I make a few pieces to order each year.', 'body' => '<p>Tell me about it.</p>'])->save();

        $this->get('/commissions')->assertInertia(fn (Assert $shown) => $shown->where('page', null));

        $page->publish();

        $this->get('/commissions')->assertInertia(fn (Assert $shown) => $shown
            ->where('page.intro', 'I make a few pieces to order each year.')
            ->where('title', 'Commissions')
        );
    }

    public function test_a_commission_request_is_stored_with_its_answers_in_the_words_shown(): void
    {
        $this->askForACommission()->assertRedirect('/commissions')->assertSessionHasNoErrors();

        $request = PieceRequest::query()->sole();
        $this->assertSame(RequestKind::Commission, $request->kind);
        $this->assertSame(RequestState::Waiting, $request->state);
        $this->assertNull($request->series_id);
        $this->assertSame([
            'piece' => 'A painted stone',
            'subject' => 'A heron',
            'size' => 'Small: fits in a hand',
            'occasion' => 'My mother’s birthday',
            'needed_by' => now()->addMonths(2)->toDateString(),
            'budget' => '$100 to $250',
        ], $request->answers);
        $this->assertSame("A heron on a flat river stone.\nShe watches them every morning.", $request->message);
        $this->assertSame(0, $request->quotes()->count());
        $this->assertDatabaseCount('orders', 0);

        Notification::assertSentTo($request, RequestReceived::class);
        Notification::assertSentTo(new AnonymousNotifiable, NewRequest::class);

        $this->get('/commissions')->assertInertia(fn (Assert $page) => $page->where('form.sent', true)->where('form.requestHref', '/request/'.$request->public_token));
    }

    public function test_the_guided_questions_are_fixed_and_only_the_kind_and_the_description_are_required(): void
    {
        $this->askForACommission(['subject' => '', 'size' => '', 'occasion' => '', 'needed_by' => '', 'budget' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['piece' => 'A painted stone'], PieceRequest::query()->sole()->answers);

        $this->askForACommission(['piece' => ''])->assertSessionHasErrors('piece');
        $this->askForACommission(['piece' => 'sculpture'])->assertSessionHasErrors('piece');
        $this->askForACommission(['size' => 'enormous'])->assertSessionHasErrors('size');
        $this->askForACommission(['budget' => '1'])->assertSessionHasErrors('budget');
        $this->askForACommission(['needed_by' => now()->subDay()->toDateString()])->assertSessionHasErrors('needed_by');
        $this->askForACommission(['needed_by' => 'soon'])->assertSessionHasErrors('needed_by');
        $this->askForACommission(['message' => ''])->assertSessionHasErrors(['message' => 'Please tell Cornelia what you have in mind.']);
        $this->askForACommission(['name' => ''])->assertSessionHasErrors('name');
        $this->askForACommission(['email' => 'rita@'])->assertSessionHasErrors('email');
        $this->askForACommission(['within_us' => '0'])->assertSessionHasErrors('within_us');
        // A field the form does not have is not kept.
        $this->askForACommission(['phone' => '555 0100', 'answers' => ['piece' => 'Mine']], from: '203.0.113.99')->assertSessionHasNoErrors();

        $this->assertSame(2, PieceRequest::query()->count());
        $this->assertSame('A painted stone', PieceRequest::query()->latest('id')->firstOrFail()->answers['piece']);
    }

    // Protections, as the Contact form's ---------------------------------------

    public function test_free_text_is_held_to_its_length_its_links_and_the_refused_patterns(): void
    {
        config(['shop.notes.refused' => ['forbiddenword']]);

        $this->askForACommission(['message' => str_repeat('a', 3001)])->assertSessionHasErrors(['message' => 'Please keep this to 3000 characters or fewer.']);
        $this->askForACommission(['message' => 'See https://a.example https://b.example https://c.example https://d.example'])->assertSessionHasErrors('message');
        $this->askForACommission(['message' => 'Please paint a FORBIDDENWORD for me'])->assertSessionHasErrors(['message' => RequestText::REFUSED]);
        $this->askForACommission(['subject' => 'a forbiddenword'])->assertSessionHasErrors(['subject' => RequestText::REFUSED]);
        $this->askForACommission(['occasion' => str_repeat('b', 201)])->assertSessionHasErrors('occasion');
        $this->askForOne(['message' => 'a forbiddenword on a sheep'])->assertSessionHasErrors(['message' => RequestText::REFUSED]);
        $this->askForOne(['message' => str_repeat('c', 1501)])->assertSessionHasErrors('message');

        $this->assertSame(0, PieceRequest::query()->count());
        Notification::assertNothingSent();
    }

    public function test_what_was_typed_is_stored_as_text_with_markup_untouched_and_control_characters_gone(): void
    {
        $this->askForACommission(['message' => "<b>Bold</b> & <script>alert(1)</script>\u{0000}\r\nline two", 'subject' => "A  heron\nand\ta frog"])->assertSessionHasNoErrors();

        $request = PieceRequest::query()->sole();
        $this->assertSame("<b>Bold</b> & <script>alert(1)</script>\nline two", $request->message);
        $this->assertSame('A heron and a frog', $request->answers['subject']);
    }

    public function test_a_program_that_fills_in_the_hidden_field_is_thanked_and_nothing_is_kept_or_sent(): void
    {
        $this->askForACommission(['topic' => 'buy now'])->assertRedirect('/commissions')->assertSessionHasNoErrors();
        $this->get('/commissions')->assertInertia(fn (Assert $page) => $page->where('form.sent', true)->where('form.requestHref', null));

        $this->askForOne(['topic' => 'x'])->assertSessionHasNoErrors();

        $this->assertSame(0, PieceRequest::query()->count());
        Notification::assertNothingSent();
    }

    public function test_a_form_sent_too_fast_too_late_or_with_a_made_up_stamp_is_refused(): void
    {
        $this->askForACommission(['started' => $this->stamp(0)])->assertSessionHasErrors('form');
        $this->askForACommission(['started' => $this->stamp(60 * 60 * 30)])->assertSessionHasErrors('started');
        $this->askForACommission(['started' => 'made-up'])->assertSessionHasErrors();
        $this->askForOne(['started' => ''])->assertSessionHasErrors();

        $this->assertSame(0, PieceRequest::query()->count());
    }

    public function test_requests_share_the_contact_forms_limits_per_connection_and_per_day(): void
    {
        $perHour = ReceiveInquiry::perAddressPerHour();

        for ($i = 0; $i < $perHour; $i++) {
            $this->askForACommission(from: '198.51.100.20')->assertSessionHasNoErrors();
        }

        $this->askForACommission(from: '198.51.100.20')->assertSessionHasErrors('form');
        // The same count as a Contact message and a series request from that connection.
        $this->askForOne(from: '198.51.100.20')->assertSessionHasErrors('form');
        $this->askForOne(from: '198.51.100.21')->assertSessionHasNoErrors();
        $this->assertSame($perHour + 1, PieceRequest::query()->count());

        config(['site.inquiries.per_day' => $perHour + 1]);
        $this->askForACommission(from: '198.51.100.22')->assertSessionHasErrors('form');
        $this->assertSame($perHour + 1, PieceRequest::query()->count());
    }

    public function test_the_emails_a_request_causes_are_bounded_and_the_request_is_kept_all_the_same(): void
    {
        config(['site.inquiries.notices_per_day' => 1, 'shop.requests.acknowledgements_per_day' => 2]);

        foreach (range(1, 3) as $n) {
            $this->askForACommission(['email' => "asker{$n}@example.test"], from: '198.51.100.'.(30 + $n))->assertSessionHasNoErrors();
        }

        $this->assertSame(3, PieceRequest::query()->count());
        $this->assertSame(
            ['new_request' => [OrderEmails::SENT, OrderEmails::HELD_BACK, OrderEmails::HELD_BACK], 'received' => [OrderEmails::SENT, OrderEmails::SENT, OrderEmails::HELD_BACK]],
            RequestEmail::query()->orderBy('id')->get()->groupBy('kind')->map(fn ($emails) => $emails->pluck('outcome')->all())->all(),
        );
        Notification::assertSentTimes(NewRequest::class, 1);
        Notification::assertSentTimes(RequestReceived::class, 2);
    }

    public function test_request_emails_count_towards_the_days_ceiling_for_mail_caused_by_strangers(): void
    {
        $before = MailAllowance::sentToday();

        $this->askForACommission()->assertSessionHasNoErrors();

        $this->assertSame($before + 2, MailAllowance::sentToday());

        // At the ceiling, nothing more is sent; the request is still kept.
        config(['site.mail.outsider_daily_limit' => MailAllowance::sentToday()]);
        $this->askForACommission(['email' => 'later@example.test'], from: '198.51.100.77')->assertSessionHasNoErrors();

        $this->assertSame(2, PieceRequest::query()->count());
        Notification::assertSentTimes(RequestReceived::class, 1);
        Notification::assertSentTimes(NewRequest::class, 1);
        $this->assertSame(
            ['new-request' => OrderEmails::HELD_BACK, 'received' => OrderEmails::HELD_BACK],
            RequestEmail::query()->orderBy('id')->get()->slice(2)->mapWithKeys(fn (RequestEmail $email): array => [explode(':', $email->marker)[0] => $email->outcome])->all(),
        );
    }

    public function test_with_no_contact_address_the_request_is_kept_and_the_history_says_the_studio_was_not_told(): void
    {
        app(SiteSettings::class)->set(SettingKey::ContactEmail, '');

        $this->askForACommission()->assertSessionHasNoErrors();

        $request = PieceRequest::query()->sole();
        $this->assertSame(OrderEmails::NO_ADDRESS, RequestEmail::query()->where('kind', 'new_request')->value('outcome'));
        Notification::assertSentTo($request, RequestReceived::class);
        Notification::assertCount(1);
    }

    // The requester's own page -----------------------------------------------

    public function test_the_requesters_page_shows_her_request_and_where_it_stands_and_never_a_price(): void
    {
        $this->askForOne()->assertSessionHasNoErrors();
        $request = PieceRequest::query()->sole();
        $address = '/request/'.$request->public_token;

        $response = $this->get($address)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/request')
            ->where('request.state', 'received')
            ->where('request.commission', false)
            ->where('request.asked', [
                ['label' => 'From the series', 'value' => 'Farmyard Animals'],
                ['label' => 'Style', 'value' => 'Sheep'],
                ['label' => 'How many', 'value' => '2'],
            ])
            ->where('request.message', 'With black faces, please.')
            ->missing('orderHref')
        );

        foreach (OrderController::HEADERS as $name => $value) {
            $this->assertSame($value, $response->headers->get($name), $name);
        }

        // A quote is sent: the page says so, and shows neither it nor its price nor its address.
        $quote = $this->sentQuote($request, ['price' => '4321', 'title' => 'QUOTETITLEMARKER']);
        $body = (string) json_encode($this->get($address)->assertInertia(fn (Assert $page) => $page
            ->where('request.state', 'quoted')
            ->where('request.payUntil', $quote->lastDay()->format('F j, Y'))
        )->viewData('page'));

        foreach (['4,321', '4321', 'QUOTETITLEMARKER', $this->quoteTokens[$quote->id], '/quote/'] as $never) {
            $this->assertStringNotContainsString($never, $body);
        }

        // Paid: it says so, and does not lead to the order's page, which
        // shows a name and a postal address (the review of Phase 5, L8).
        $order = $this->payQuote($quote);
        $paid = $this->get($address)->assertInertia(fn (Assert $page) => $page
            ->where('request.state', 'paid')
            ->missing('orderHref')
        );
        $this->assertStringNotContainsString($order->public_token, (string) $paid->getContent());
    }

    public function test_a_wrong_address_for_a_request_is_not_found_whatever_it_looks_like(): void
    {
        $request = $this->commissionRequest();

        $this->get('/request/'.$request->public_token)->assertOk();

        foreach ([
            str_repeat('a', 64),
            strrev($request->public_token),
            substr($request->public_token, 0, 63).($request->public_token[63] === 'a' ? 'b' : 'a'),
            substr($request->public_token, 0, 63),
            $request->public_token.'a',
            (string) $request->id,
            strtolower($request->public_token) === $request->public_token ? strtoupper($request->public_token) : strtolower($request->public_token),
        ] as $wrong) {
            if ($wrong === $request->public_token) {
                continue;
            }

            $this->get('/request/'.$wrong)->assertNotFound();
        }
    }
}
