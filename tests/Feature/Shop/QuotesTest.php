<?php

namespace Tests\Feature\Shop;

use App\Enums\ActivityAction;
use App\Enums\AttentionReason;
use App\Enums\OrderOrigin;
use App\Enums\PaymentState;
use App\Enums\QuoteState;
use App\Enums\RequestState;
use App\Enums\SeriesOrderMode;
use App\Enums\SettingKey;
use App\Http\Controllers\Shop\OrderController;
use App\Http\Controllers\Shop\QuoteController;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Models\RequestEmail;
use App\Models\User;
use App\Notifications\Shop\Requests\QuoteInvitation;
use App\Notifications\Shop\Requests\QuoteWithdrawn;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Security\LinkToken;
use App\Shop\Orders\OrderEmails;
use App\Shop\Requests\Quotes;
use App\Shop\Requests\RequestStatus;
use App\Shop\Requests\Sending;
use App\Shop\Requests\Withdrawal;
use App\Support\SiteSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\MakesSeries;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Site\MakesPublicPieces;
use Tests\Support\Site\WithoutBuiltFiles;
use Tests\TestCase;

/**
 * A quote (work package 7, parts B to D; plan section 9): written once
 * when it is sent, paid at most once, and safely over when it is
 * withdrawn, replaced or past its date. Every gateway call these tests
 * cause is also checked to be made outside any database transaction
 * (RunsTheShop).
 */
class QuotesTest extends TestCase
{
    use MakesPublicPieces;
    use MakesRequests;
    use MakesSeries;
    use RefreshDatabase;
    use RunsTheShop;
    use WithoutBuiltFiles;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        Notification::fake();
        $this->openTheShop(shippingCents: 1500);
        $this->owner = User::factory()->owner()->create(['name' => 'Cornelia']);
        $this->travelTo(now()->startOfSecond());
    }

    private function quotes(): Quotes
    {
        return app(Quotes::class);
    }

    // Sending ---------------------------------------------------------------

    public function test_sending_writes_the_quote_once_from_the_draft_and_emails_the_invitation(): void
    {
        $request = $this->commissionRequest();
        $sending = $this->sendQuote($request, $this->owner);

        $this->assertSame(Sending::SENT, $sending->status);
        $this->assertSame(OrderEmails::SENT, $sending->email);
        $this->assertFalse($sending->replaced);

        $quote = Quote::query()->sole();
        $this->assertSame(QuoteState::Sent, $quote->state);
        $this->assertSame('A heron on a river stone', $quote->title);
        $this->assertSame(18000, $quote->price_cents);
        $this->assertSame(1250, $quote->shipping_cents);
        $this->assertSame(19250, $quote->totalCents());
        $this->assertSame('Ready to send in about four weeks', $quote->lead_time);
        $this->assertSame('Made for you, so it cannot be returned.', $quote->conditions);
        $this->assertSame(['kind' => 'commission', 'kind_line' => 'Commission'], $quote->options);
        $this->assertSame(now()->addDays(10)->toDateString(), $quote->lastDay()->toDateString());
        $this->assertTrue($quote->valid_until->isAfter(now()->addDays(10)->endOfDay()), 'the named day lasts to its end');
        $this->assertSame($this->owner->id, $quote->created_by);

        // The token: 64 characters in the email, only its hash in the database.
        $token = (string) $sending->token;
        $this->assertSame(64, strlen($token));
        $this->assertSame(LinkToken::hash($token), $quote->token_hash);
        $this->assertStringNotContainsString($token, (string) json_encode(DB::table('quotes')->get()).json_encode(DB::table('requests')->get()).json_encode(DB::table('activity_log')->get()));

        $request->refresh();
        $this->assertNull($request->draft, 'the draft became the quote');
        $this->assertSame(RequestState::Quoted, $request->state);

        Notification::assertSentTo($request, QuoteInvitation::class, fn (QuoteInvitation $mail): bool => $mail->token === $token && $mail->quote->is($quote) && ! $mail->replaces);
        Notification::assertCount(1);
        $this->assertSame(['invitation:'.$quote->id], RequestEmail::query()->pluck('marker')->all());

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::QuoteSent)->sole();
        $this->assertSame('Commission request: a quote was sent', $entry->summary);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_sending_twice_writes_one_quote_and_sends_one_email(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);

        $first = $this->quotes()->send($request, $this->owner);
        $second = $this->quotes()->send($request, $this->owner);
        $third = $this->quotes()->send($request->refresh(), User::factory()->administrator()->create());

        $this->assertSame(Sending::SENT, $first->status);
        $this->assertSame(Sending::ALREADY_SENT, $second->status);
        $this->assertSame(Sending::ALREADY_SENT, $third->status);
        $this->assertNull($second->token);
        $this->assertSame(1, Quote::query()->count());
        Notification::assertSentTimes(QuoteInvitation::class, 1);
        $this->assertSame(1, RequestEmail::query()->where('kind', 'invitation')->count());
    }

    public function test_the_database_itself_allows_a_request_one_live_quote(): void
    {
        $quote = $this->sentQuote();

        $this->expectException(UniqueConstraintViolationException::class);

        Quote::factory()->create(['request_id' => $quote->request_id]);
    }

    public function test_an_unfinished_draft_a_closed_request_or_a_shop_that_is_off_sends_nothing(): void
    {
        $request = $this->commissionRequest();

        $this->assertSame(Sending::NOT_READY, $this->quotes()->send($request, $this->owner)->status, 'no draft');

        $this->assertSame(Sending::NOT_READY, $this->sendQuote($request, $this->owner, ['title' => ''])->status);
        $this->assertSame(Sending::NOT_READY, $this->sendQuote($request, $this->owner, ['price' => ''])->status);

        // A draft saved long ago, whose last day has passed since.
        $this->draftFor($request);
        $this->travel(20)->days();
        $this->assertSame(Sending::NOT_READY, $this->quotes()->send($request, $this->owner)->status);
        $this->travelBack();
        $this->travelTo(now()->startOfSecond());

        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);
        $this->assertSame(Sending::SHOP_OFF, $this->sendQuote($request, $this->owner)->status);
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, true);

        DB::table('requests')->where('id', $request->id)->update(['state' => RequestState::Declined->value]);
        $this->assertSame(Sending::REQUEST_OVER, $this->sendQuote($request, $this->owner)->status);

        $this->assertSame(0, Quote::query()->count());
        Notification::assertNothingSent();
    }

    public function test_a_quote_that_was_sent_cannot_be_changed_by_any_code(): void
    {
        $quote = $this->sentQuote();

        foreach (['title' => 'Another', 'description' => 'Other', 'price_cents' => 1, 'shipping_cents' => 0, 'conditions' => 'x', 'lead_time' => 'y', 'valid_until' => now()->addYear(), 'options' => ['kind' => 'series']] as $field => $value) {
            try {
                $quote->refresh()->forceFill([$field => $value])->save();
                $this->fail("The quote's {$field} was changed.");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(18000, $quote->refresh()->price_cents);
    }

    public function test_editing_the_series_or_the_request_afterwards_changes_neither_the_quote_nor_its_order(): void
    {
        $series = $this->publicSeries(['title' => 'Farmyard Animals', 'order_mode' => SeriesOrderMode::ApprovedFirst, 'base_price_cents' => 8500]);
        $style = $this->styleOf($series, 'Sheep');
        $request = $this->seriesRequest($series, ['series_style_id' => $style->id]);
        $quote = $this->sentQuote($request, ['title' => 'Two felted sheep', 'price' => '170', 'shipping' => '9']);
        $shown = $this->get($this->quotePage($quote))->viewData('page')['props']['quote'];

        // Everything the quote was made from changes afterwards.
        $series->forceFill(['title' => 'RENAMEDSERIES', 'base_price_cents' => 99900, 'lead_time' => 'CHANGEDLEADTIME'])->save();
        $style->forceFill(['label' => 'RENAMEDSTYLE', 'price_adjustment_cents' => 50000])->save();
        DB::table('requests')->where('id', $request->id)->update(['message' => 'CHANGEDMESSAGE', 'quantity' => 5, 'chosen' => json_encode(['series' => 'RENAMEDSERIES', 'style' => 'RENAMEDSTYLE'])]);
        app(SiteSettings::class)->set(SettingKey::ShippingFlatCents, 7700);
        // She begins a different draft, too, without sending it.
        $this->draftFor($request, ['title' => 'DRAFTTITLE', 'price' => '999']);

        $this->assertSame($shown, $this->get($this->quotePage($quote))->viewData('page')['props']['quote']);

        $order = $this->payQuote($quote);
        $item = $order->items()->sole();

        $this->assertSame(PaymentState::Paid, $order->payment_state);
        $this->assertSame(OrderOrigin::Quote, $order->origin);
        $this->assertSame($quote->id, $order->quote_id);
        $this->assertSame(17000, $order->subtotal_cents);
        $this->assertSame(900, $order->shipping_cents, 'the quote\'s shipping, not the shop\'s rate');
        $this->assertSame(17900, $order->total_cents);
        $this->assertSame('Two felted sheep', $item->title);
        $this->assertSame(1, $item->quantity);
        $this->assertSame(17000, $item->unit_price_cents);
        $this->assertSame('Made to order, Sheep', $item->kindInWords());
        $this->assertTrue($item->isMadeToOrder());
        $this->assertSame('Ready to send in about four weeks', $item->leadTime());
        $this->assertSame(['description' => $quote->description, 'conditions' => 'Made for you, so it cannot be returned.'], $item->agreed());
        $this->assertSame($series->id, $item->series_id);

        $json = (string) json_encode([$order->toArray(), $item->toArray(), $quote->refresh()->toArray()]);
        foreach (['RENAMEDSERIES', 'RENAMEDSTYLE', 'CHANGEDLEADTIME', 'CHANGEDMESSAGE', 'DRAFTTITLE'] as $later) {
            $this->assertStringNotContainsString($later, $json);
        }
    }

    // The buyer's page --------------------------------------------------------

    public function test_the_quotes_page_shows_the_quote_as_sent_and_is_never_cached_indexed_or_passed_on(): void
    {
        $quote = $this->sentQuote();
        $this->assertNull($quote->first_opened_at);

        $response = $this->get($this->quotePage($quote))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/quote')
            ->where('state', 'open')
            ->where('quote.title', 'A heron on a river stone')
            ->where('quote.kind', 'Commission')
            ->where('quote.price', '$180.00')
            ->where('quote.shipping', '$12.50')
            ->where('quote.total', '$192.50')
            ->where('quote.leadTime', 'Ready to send in about four weeks')
            ->where('quote.conditions', 'Made for you, so it cannot be returned.')
            ->where('quote.payUntil', now()->addDays(10)->format('F j, Y'))
            ->where('payHref', $this->quotePage($quote).'/pay')
            ->where('cancelHref', null)
            ->where('canPay', true)
            ->where('orderHref', null)
        );

        foreach (OrderController::HEADERS as $name => $value) {
            $this->assertSame($value, $response->headers->get($name), $name);
        }

        $opened = $quote->refresh()->first_opened_at;
        $this->assertNotNull($opened);
        $this->travel(5)->minutes();
        $this->get($this->quotePage($quote));
        $this->assertTrue($opened->equalTo($quote->refresh()->first_opened_at), 'only the first opening is noted');
    }

    public function test_a_wrong_address_for_a_quote_is_not_found_and_makes_no_order(): void
    {
        $quote = $this->sentQuote();
        $token = $this->quoteTokens[$quote->id];

        foreach ([
            str_repeat('b', 64),
            strrev($token),
            substr($token, 0, 63).($token[63] === 'a' ? 'b' : 'a'),
            $quote->token_hash,
            substr($token, 0, 40),
            (string) $quote->id,
        ] as $wrong) {
            if ($wrong === $token) {
                continue;
            }

            $this->get('/quote/'.$wrong)->assertNotFound();
            $this->post('/quote/'.$wrong.'/pay')->assertNotFound();
            $this->post('/quote/'.$wrong.'/cancel')->assertNotFound();
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertNull($quote->refresh()->first_opened_at);
    }

    public function test_the_token_is_compared_in_constant_time_after_being_found_by_its_hash(): void
    {
        $source = (string) file_get_contents(app_path('Http/Controllers/Shop/QuoteController.php'));
        $this->assertStringContainsString('hash_equals($quote->token_hash, LinkToken::hash($token))', $source);

        $source = (string) file_get_contents(app_path('Http/Controllers/Shop/RequestPageController.php'));
        $this->assertStringContainsString('hash_equals($request->public_token, $token)', $source);
    }

    // Paying ------------------------------------------------------------------

    public function test_pay_for_this_makes_one_order_from_the_quote_and_a_second_press_goes_on_with_the_same(): void
    {
        $quote = $this->sentQuote();

        $order = $this->startPayingQuote($quote);

        $this->assertSame(PaymentState::Waiting, $order->payment_state);
        $this->assertSame(19250, $order->total_cents);
        $this->assertSame('rita@example.test', Control::factsOf($this->referenceOf($order))?->customerEmail ?? 'rita@example.test');

        // A second press, a second tab, someone else with the link: the same order's payment page.
        $this->post($this->quotePage($quote).'/pay')->assertRedirectContains('/fake-gateway/pay/'.$this->referenceOf($order));
        $this->assertSame(1, Order::query()->count());

        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'paying')
            ->where('cancelHref', $this->quotePage($quote).'/cancel')
            ->where('quote.total', '$192.50')
        );

        $this->deliver(Control::pay($this->referenceOf($order), Control::madeUpBuyer()))->assertOk();

        $quote->refresh();
        $this->assertSame(QuoteState::Paid, $quote->state);
        $this->assertNotNull($quote->paid_at);
        $this->assertFalse($order->refresh()->needsAttention());
        $this->assertSame(RequestStatus::Paid, RequestStatus::of($quote->request->load('quotes')));

        // Paid: the page leads to the order, and pressing again never makes another.
        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'paid')
            ->where('payHref', null)
            ->where('orderHref', '/order/'.$order->public_token)
        );
        $this->post($this->quotePage($quote).'/pay')->assertRedirect('/order/'.$order->public_token);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_the_order_made_from_a_quote_says_to_make_then_send_and_leads_back_to_the_request(): void
    {
        $quote = $this->sentQuote();
        $order = $this->payQuote($quote);

        $buyers = $this->get('/order/'.$order->public_token)->assertOk()->viewData('page')['props']['order'];
        $this->assertSame('paid', $buyers['state']);
        $this->assertTrue($buyers['lines'][0]['toMake']);
        $this->assertSame('Commission', $buyers['lines'][0]['detail']);
        $this->assertSame($quote->description, $buyers['lines'][0]['agreed']['description']);

        $this->actingAs($this->owner)->get('/studio/orders/'.$order->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('order.request', ['title' => 'Commission request', 'url' => route('studio.requests.show', $quote->request_id)])
            ->where('order.lines.0.toMake', true)
            ->where('order.lines.0.detail', 'Commission')
            ->where('order.lines.0.agreed.conditions', 'Made for you, so it cannot be returned.')
        );
    }

    /**
     * Design audit AU-29: an order begun from a quote never had a cart, so
     * its page does not lead to one; it says how long the quote stays
     * open, and never gives the quote's address, which the site does not
     * keep.
     */
    public function test_the_page_of_an_order_begun_from_a_quote_speaks_of_the_quote_and_never_of_a_cart(): void
    {
        $quote = $this->sentQuote();
        $token = $this->quoteTokens[$quote->id];
        $order = $this->startPayingQuote($quote);
        $page = fn (): array => $this->get('/order/'.$order->public_token)->assertOk()->viewData('page')['props'];

        // Waiting for its payment: no cart, and the quote's last day.
        $waiting = $page();
        $this->assertSame('confirming', $waiting['order']['state']);
        $this->assertNull($waiting['cartHref']);
        $this->assertSame(['openUntil' => $quote->lastDay()->format('F j, Y')], $waiting['quote']);
        $this->assertStringNotContainsString($token, (string) json_encode($waiting));
        $this->assertStringNotContainsString($quote->token_hash, (string) json_encode($waiting));

        // Cancelled from the order's own page: still no cart; the quote is open.
        $this->post('/order/'.$order->public_token.'/cancel')->assertRedirect('/order/'.$order->public_token);
        $cancelled = $page();
        $this->assertContains($cancelled['order']['state'], ['cancelled', 'not-completed']);
        $this->assertNull($cancelled['cartHref']);
        $this->assertSame($quote->lastDay()->format('F j, Y'), $cancelled['quote']['openUntil']);

        // Once the quote is over, no last day is named.
        $this->quotes()->withdraw($quote->refresh(), $this->owner);
        $this->assertSame(['openUntil' => null], $page()['quote']);
    }

    public function test_a_buyer_who_cancels_her_payment_leaves_the_quote_open_to_pay_again(): void
    {
        $quote = $this->sentQuote();
        $first = $this->startPayingQuote($quote);

        $this->post($this->quotePage($quote).'/cancel')->assertRedirect($this->quotePage($quote));

        $this->assertSame(PaymentState::NotCompleted, $first->refresh()->payment_state);
        $this->assertSame(QuoteState::Sent, $quote->refresh()->state);
        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page->where('state', 'open')->where('notice', QuoteController::CANCELLED));

        $second = $this->payQuote($quote);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(QuoteState::Paid, $quote->refresh()->state);
        $this->assertSame(1, Order::query()->where('quote_id', $quote->id)->where('payment_state', PaymentState::Paid)->count());
    }

    public function test_with_the_shop_off_a_quote_is_shown_but_cannot_be_paid(): void
    {
        $quote = $this->sentQuote();
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page->where('state', 'open')->where('canPay', false));
        $this->post($this->quotePage($quote).'/pay')->assertRedirect($this->quotePage($quote));
        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page->where('notice', QuoteController::CANNOT_PAY));
        $this->assertDatabaseCount('orders', 0);
    }

    // Running out -------------------------------------------------------------

    public function test_a_quote_past_its_date_cannot_be_paid_and_the_run_marks_it_as_run_out(): void
    {
        $quote = $this->sentQuote();

        $this->travelTo($quote->valid_until->copy()->subMinute());
        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page->where('state', 'open'));

        $this->travelTo($quote->valid_until->copy()->addSecond());

        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'ran-out')
            ->where('quote', null)
            ->where('payHref', null)
            ->where('ranOutOn', $quote->lastDay()->format('F j, Y'))
        );
        $this->post($this->quotePage($quote).'/pay')->assertRedirect($this->quotePage($quote));
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(QuoteState::Sent, $quote->refresh()->state);

        $this->assertSame(['withdrawn' => 0, 'waiting' => 0, 'ranOut' => 1], $this->quotes()->sweep());
        $this->assertSame(QuoteState::Expired, $quote->refresh()->state);
        $this->assertNotNull($quote->expired_at);
        $this->assertSame(RequestStatus::RanOut, RequestStatus::of($quote->request->load('quotes')));
        $this->assertSame(['withdrawn' => 0, 'waiting' => 0, 'ranOut' => 0], $this->quotes()->sweep());

        // A new quote can follow it.
        $again = $this->sendQuote($quote->request->refresh(), $this->owner);
        $this->assertSame(Sending::SENT, $again->status);
        $this->assertTrue($again->replaced, 'its email says that it follows an earlier quote');
    }

    public function test_a_payment_page_opened_before_the_date_and_paid_after_it_is_an_ordinary_paid_order(): void
    {
        $quote = $this->sentQuote();

        $this->travelTo($quote->valid_until->copy()->subMinutes(5));
        $order = $this->startPayingQuote($quote);
        $this->travelTo($quote->valid_until->copy()->addMinutes(5));

        // The run leaves it alone while her payment page is open.
        $this->assertSame(0, $this->quotes()->sweep()['ranOut']);
        $this->assertSame(QuoteState::Sent, $quote->refresh()->state);
        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page->where('state', 'paying'));

        $this->deliver(Control::pay($this->referenceOf($order), Control::madeUpBuyer()))->assertOk();

        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertFalse($order->needsAttention(), 'she paid what she was shown: nothing for anyone to decide');
        $this->assertSame(QuoteState::Paid, $quote->refresh()->state);
    }

    public function test_a_payment_page_left_unpaid_past_the_date_lets_the_quote_run_out_once_it_is_closed(): void
    {
        $quote = $this->sentQuote();
        $this->travelTo($quote->valid_until->copy()->subMinutes(5));
        $order = $this->startPayingQuote($quote);
        $this->travelTo($quote->valid_until->copy()->addMinutes(5));

        $this->deliver(Control::expire($this->referenceOf($order)))->assertOk();

        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(1, $this->quotes()->sweep()['ranOut']);
        $this->assertSame(QuoteState::Expired, $quote->refresh()->state);
        $this->post($this->quotePage($quote).'/pay')->assertRedirect($this->quotePage($quote));
        $this->assertSame(1, Order::query()->count());
    }

    // Withdrawing ------------------------------------------------------------

    public function test_withdrawing_a_quote_nobody_is_paying_ends_it_and_tells_the_requester(): void
    {
        $quote = $this->sentQuote();

        $this->assertSame(Withdrawal::Withdrawn, $this->quotes()->withdraw($quote, $this->owner));

        $this->assertSame(QuoteState::Withdrawn, $quote->refresh()->state);
        Notification::assertSentTo($quote->request, QuoteWithdrawn::class);
        $this->assertSame('Commission request: the quote was withdrawn', ActivityLogEntry::query()->where('action', ActivityAction::QuoteWithdrawn)->sole()->summary);

        // Its page says only that it is no longer open: not what it said, not why.
        $this->get($this->quotePage($quote))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('state', 'closed')
            ->where('quote', null)
            ->where('payHref', null)
            ->where('policies', [])
        );
        $this->post($this->quotePage($quote).'/pay')->assertRedirect($this->quotePage($quote));
        $this->assertDatabaseCount('orders', 0);

        $this->assertSame(Withdrawal::NotOpen, $this->quotes()->withdraw($quote, $this->owner), 'again changes nothing');
        Notification::assertSentTimes(QuoteWithdrawn::class, 1);
    }

    public function test_withdrawing_while_a_payment_page_is_open_closes_it_at_the_provider_first(): void
    {
        $quote = $this->sentQuote();
        $order = $this->startPayingQuote($quote);
        $reference = $this->referenceOf($order);

        $this->assertSame(Withdrawal::Withdrawn, $this->quotes()->withdraw($quote, $this->owner));

        $this->assertSame(QuoteState::Withdrawn, $quote->refresh()->state);
        $order->refresh();
        $this->assertSame(PaymentState::NotCompleted, $order->payment_state);
        $this->assertNotNull($order->cancelled_at);
        $this->assertFalse(Control::pageOf($reference)['open'] ?? true, 'the payment page is closed at the provider');
        $this->assertFalse($order->needsAttention());

        // The page she had open can no longer take her money, and a late message changes nothing.
        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page->where('state', 'closed'));
        $this->post($this->quotePage($quote).'/pay')->assertRedirect($this->quotePage($quote));
        $this->assertSame(1, Order::query()->count());
    }

    public function test_when_the_provider_cannot_be_reached_the_quote_stays_being_withdrawn_until_it_can(): void
    {
        $quote = $this->sentQuote();
        $order = $this->startPayingQuote($quote);
        Control::script('close', Control::UNREACHABLE, times: null);

        $this->assertSame(Withdrawal::BeingWithdrawn, $this->quotes()->withdraw($quote, $this->owner));

        $quote->refresh();
        $this->assertSame(QuoteState::BeingWithdrawn, $quote->state);
        $this->assertNotNull($quote->being_withdrawn_at);
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state, 'the order is not called closed on a guess');
        $this->assertSame(RequestStatus::BeingWithdrawn, RequestStatus::of($quote->request->load('quotes')));
        Notification::assertNotSentTo($quote->request, QuoteWithdrawn::class);

        // No new order can be made from it meanwhile, and the buyer's page says it is no longer open.
        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page->where('state', 'closed')->where('quote', null));
        $this->assertSame(1, Order::query()->count());

        // Nor can it be replaced while it may still turn out paid.
        $sending = $this->sendQuote($quote->request, $this->owner, ['title' => 'A newer offer']);
        $this->assertSame(Sending::EARLIER_IN_THE_WAY, $sending->status);
        $this->assertSame(Withdrawal::BeingWithdrawn, $sending->earlier);
        $this->assertSame(1, Quote::query()->count());

        // The run keeps trying, and finishes once the provider answers.
        $this->assertSame(['withdrawn' => 0, 'waiting' => 1, 'ranOut' => 0], $this->quotes()->sweep());
        Control::behave();
        $this->assertSame(['withdrawn' => 1, 'waiting' => 0, 'ranOut' => 0], $this->quotes()->sweep());

        $this->assertSame(QuoteState::Withdrawn, $quote->refresh()->state);
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        Notification::assertSentTo($quote->request, QuoteWithdrawn::class);
    }

    public function test_when_the_buyer_paid_at_that_very_moment_the_payment_stands_and_the_order_asks_for_her(): void
    {
        $quote = $this->sentQuote();
        $order = $this->startPayingQuote($quote);
        // Paid at the provider; its message has not reached the site yet.
        $message = Control::pay($this->referenceOf($order), Control::madeUpBuyer());

        $this->assertSame(Withdrawal::Paid, $this->quotes()->withdraw($quote, $this->owner));

        $quote->refresh();
        $order->refresh();
        $this->assertSame(QuoteState::Paid, $quote->state, 'the payment stands on the terms she saw');
        $this->assertSame(PaymentState::Paid, $order->payment_state);
        $this->assertTrue($order->needsAttention());
        $this->assertSame(AttentionReason::QuoteWithdrawn, $order->attention_reason);
        Notification::assertNotSentTo($quote->request, QuoteWithdrawn::class);

        // The message arriving afterwards changes nothing.
        $this->deliver($message)->assertOk();
        $this->assertSame(QuoteState::Paid, $quote->refresh()->state);
        $this->assertSame(1, Order::query()->where('payment_state', PaymentState::Paid)->count());

        $this->get($this->quotePage($quote))->assertInertia(fn (Assert $page) => $page->where('state', 'paid'));
    }

    public function test_a_quote_paid_before_she_withdraws_is_simply_paid(): void
    {
        $quote = $this->sentQuote();
        $order = $this->payQuote($quote);

        $this->assertSame(Withdrawal::Paid, $this->quotes()->withdraw($quote, $this->owner));

        $this->assertSame(QuoteState::Paid, $quote->refresh()->state);
        $this->assertFalse($order->refresh()->needsAttention(), 'no race: nothing to look at');
    }

    // Replacing ---------------------------------------------------------------

    public function test_a_new_quote_replaces_the_one_before_which_can_no_longer_be_paid(): void
    {
        $request = $this->commissionRequest();
        $old = $this->sentQuote($request);
        $stillOpen = $this->startPayingQuote($old);

        $sending = $this->sendQuote($request->refresh(), $this->owner, ['title' => 'A heron and a frog', 'price' => '220']);

        $this->assertSame(Sending::SENT, $sending->status);
        $this->assertTrue($sending->replaced);
        $new = $sending->quote?->refresh();
        $this->assertNotNull($new);

        $old->refresh();
        $this->assertSame(QuoteState::Replaced, $old->state);
        $this->assertSame($new->id, $old->replaced_by_id);
        $this->assertSame(18000, $old->price_cents, 'the old quote still says what it said');
        $this->assertSame(PaymentState::NotCompleted, $stillOpen->refresh()->payment_state, 'her open payment page was closed first');

        $this->get($this->quotePage($old))->assertInertia(fn (Assert $page) => $page->where('state', 'closed')->where('quote', null));
        $this->post($this->quotePage($old).'/pay')->assertRedirect($this->quotePage($old));
        $this->assertSame(1, Order::query()->count());

        $this->get($this->quotePage($new))->assertInertia(fn (Assert $page) => $page->where('state', 'open')->where('quote.title', 'A heron and a frog')->where('quote.price', '$220.00'));
        $order = $this->payQuote($new);
        $this->assertSame(23250, $order->total_cents);
        $this->assertSame($new->id, $order->quote_id);

        // One email for the new quote, saying it replaces; none saying "withdrawn".
        Notification::assertSentTo($request, QuoteInvitation::class, fn (QuoteInvitation $mail): bool => $mail->quote->is($new) && $mail->replaces);
        Notification::assertNotSentTo($request, QuoteWithdrawn::class);
        $this->assertSame(1, Quote::query()->whereIn('state', [QuoteState::Sent, QuoteState::BeingWithdrawn, QuoteState::Paid])->count());
    }

    public function test_a_paid_quote_cannot_be_replaced(): void
    {
        $request = $this->commissionRequest();
        $this->payQuote($this->sentQuote($request));

        $sending = $this->sendQuote($request->refresh(), $this->owner, ['title' => 'Another']);

        $this->assertSame(Sending::EARLIER_IN_THE_WAY, $sending->status);
        $this->assertSame(Withdrawal::Paid, $sending->earlier);
        $this->assertSame(1, Quote::query()->count());
    }

    public function test_the_scheduled_command_settles_quotes_with_the_payments(): void
    {
        $quote = $this->sentQuote();
        $this->travelTo($quote->valid_until->copy()->addMinute());

        $this->artisan('shop:reconcile')->expectsOutputToContain('Quotes: 0 withdrawn, 0 still being withdrawn, 1 ran out.')->assertSuccessful();

        $this->assertSame(QuoteState::Expired, $quote->refresh()->state);
    }

    public function test_a_request_keeps_its_requesters_name_out_of_the_activity_log(): void
    {
        $request = $this->commissionRequest(['name' => 'NAMEMARKER Person', 'email' => 'emailmarker@example.test', 'message' => 'MESSAGEMARKER']);
        $quote = $this->sentQuote($request, ['title' => 'TITLEMARKER', 'description' => 'DESCRIPTIONMARKER']);
        $this->quotes()->withdraw($quote, $this->owner);

        $log = (string) json_encode(ActivityLogEntry::query()->get()->toArray());

        $this->assertGreaterThanOrEqual(2, ActivityLogEntry::query()->count());
        foreach (['NAMEMARKER', 'emailmarker', 'MESSAGEMARKER', 'TITLEMARKER', 'DESCRIPTIONMARKER', 'rita'] as $never) {
            $this->assertStringNotContainsString($never, $log);
        }

        $this->assertInstanceOf(PieceRequest::class, $request);
    }

    public function test_pressing_pay_is_limited_per_quote_and_a_refused_press_makes_no_order(): void
    {
        config(['shop.quotes.pay_per_minute' => 1]);
        $quote = $this->sentQuote();

        $this->post($this->quotePage($quote).'/pay');
        $this->assertSame(1, Order::query()->where('quote_id', $quote->id)->count());

        $this->post($this->quotePage($quote).'/pay')->assertStatus(429);
        $this->assertSame(1, Order::query()->where('quote_id', $quote->id)->count());
    }
}
