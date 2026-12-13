<?php

namespace Tests\Feature\Shop;

use App\Enums\CheckoutState;
use App\Enums\QuoteState;
use App\Enums\SettingKey;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Quote;
use App\Models\RequestEmail;
use App\Models\User;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\OwedEmails;
use App\Shop\Requests\Quotes;
use App\Shop\Requests\Sending;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\Support\Shop\MakesOrders;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Site\MakesPublicPieces;
use Tests\Support\Site\WithoutBuiltFiles;
use Tests\TestCase;

/**
 * What the studio does to a request or a quote is finished even when the
 * process stopped half way (the review of Phase 5: M3, L4, L5, L8, L9,
 * and what was open after package 7).
 *
 * A quote is written in one transaction and its invitation emailed after
 * it; the same goes for a withdrawal's note, a decline's and an order's
 * cancellation. Whatever is owed (the state says it should have gone, and
 * no row says what became of it) is sent by the minute's run. Emails here
 * are sent for real through the array mailer.
 */
class QuoteSendingRecoversTest extends TestCase
{
    use MakesOrders;
    use MakesPublicPieces;
    use MakesRequests;
    use RefreshDatabase;
    use RunsTheShop;
    use WithoutBuiltFiles;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        $this->openTheShop(shippingCents: 1500);
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => 'studio.contact@example.com']);
        $this->owner = User::factory()->owner()->create(['name' => 'Cornelia']);
        $this->travelTo(now()->startOfSecond());
    }

    /** Handing an email to the queue fails, this many times: as a process that stopped there. */
    private function mailBreaks(int $times = 1): void
    {
        Event::listen(NotificationSending::class, function () use (&$times): void {
            if ($times-- > 0) {
                throw new RuntimeException('The process stopped before the email was handed over.');
            }
        });
    }

    /**
     * @return list<array{to: string, subject: string, text: string}>
     */
    private function mails(): array
    {
        $mails = [];

        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $sent) {
            /** @var Email $email */
            $email = $sent->getOriginalMessage();
            $mails[] = [
                'to' => implode(',', array_map(fn ($address): string => $address->getAddress(), $sent->getEnvelope()->getRecipients())),
                'subject' => (string) $email->getSubject(),
                'text' => html_entity_decode((string) $email->getTextBody(), ENT_QUOTES | ENT_HTML5),
            ];
        }

        return $mails;
    }

    /** The quote's link as an email gave it. */
    private function linkIn(string $text): string
    {
        $this->assertSame(1, preg_match('~/quote/([A-Za-z0-9]{64})~', $text, $found), $text);

        return '/quote/'.$found[1];
    }

    private function owed(): int
    {
        return app(OwedEmails::class)->send();
    }

    // M3 ----------------------------------------------------------------------

    /** M3: the quote was committed, the invitation never went, and the link could not be had again. */
    /**
     * Two presses of send: the second reads the request (its draft still
     * there) just before the first commits, and its quotes just after.
     * Seen together, the quote just sent looked like an earlier one to be
     * replaced, and was withdrawn with nothing in its place (CI, 12 Dec
     * 2026, QuotesAtOnceTest). Here the first press runs in exactly that
     * gap.
     */
    public function test_a_press_that_reads_between_another_press_and_its_commit_leaves_the_sent_quote_alone(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);
        $quotes = app(Quotes::class);
        $first = null;
        $inside = false;

        DB::listen(function ($query) use (&$first, &$inside, $quotes, $request): void {
            if ($first === null && ! $inside && preg_match('/^select \* from [`"]?requests[`"]? where/i', $query->sql) === 1) {
                $inside = true;
                $first = $quotes->send($request, $this->owner);
            }
        });

        $second = $quotes->send($request, $this->owner);

        $this->assertInstanceOf(Sending::class, $first);
        $this->assertSame(Sending::SENT, $first->status);
        $this->assertSame(Sending::ALREADY_SENT, $second->status);
        $quote = Quote::query()->sole();
        $this->assertSame(QuoteState::Sent, $quote->state, 'The quote just sent to the buyer was withdrawn.');
        $this->assertSame(['invitation:'.$quote->id], RequestEmail::query()->pluck('marker')->all());
    }

    public function test_a_quote_written_without_its_invitation_is_invited_by_the_run_with_a_link_that_works(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);
        $this->mailBreaks();

        try {
            app(Quotes::class)->send($request, $this->owner);
            $this->fail('The hand-over was to fail.');
        } catch (RuntimeException) {
            // The process stopped here.
        }

        $quote = Quote::query()->sole();
        $this->assertSame(QuoteState::Sent, $quote->state, 'the quote is written and can be paid');
        $this->assertSame(0, RequestEmail::query()->where('kind', 'invitation')->count(), 'and nobody has its link');
        $this->assertSame([], $this->mails());

        // Not in the first moments: the request that wrote it may still be at it.
        $this->assertSame(0, $this->owed());
        $this->travel(3)->minutes();
        $this->assertSame(1, $this->owed());

        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame('rita@example.test', $mails[0]['to']);
        $this->get($this->linkIn($mails[0]['text']))->assertOk();
        $this->assertSame(['sent'], RequestEmail::query()->where('kind', 'invitation')->pluck('outcome')->all());

        // Once: the next run sends nothing more.
        $this->travel(3)->minutes();
        $this->assertSame(0, $this->owed());
        $this->assertCount(1, $this->mails());
    }

    public function test_pressing_send_again_for_a_quote_whose_invitation_never_went_sends_it(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);
        $this->mailBreaks();

        try {
            app(Quotes::class)->send($request, $this->owner);
        } catch (RuntimeException) {
        }

        $again = app(Quotes::class)->send($request->refresh(), $this->owner);

        $this->assertSame([Sending::SENT, 'sent'], [$again->status, $again->email]);
        $this->assertSame(1, Quote::query()->count(), 'the same quote, not a second');
        $this->get('/quote/'.$again->token)->assertOk();
        $this->assertCount(1, $this->mails());

        // And a press after that is "already sent", as ever.
        $this->assertSame(Sending::ALREADY_SENT, app(Quotes::class)->send($request->refresh(), $this->owner)->status);
        $this->assertCount(1, $this->mails());
    }

    public function test_a_stop_while_the_new_link_is_being_sent_leaves_the_quote_as_it_was_and_the_next_try_sends(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);
        $this->mailBreaks(2);

        try {
            app(Quotes::class)->send($request, $this->owner);
        } catch (RuntimeException) {
        }

        $quote = Quote::query()->sole();
        $hash = $quote->token_hash;
        $this->travel(3)->minutes();

        // The run's own try stops too: nothing is half done.
        $this->assertSame(0, $this->owed());
        $this->assertSame($hash, $quote->refresh()->token_hash, 'no new link is kept without its email');
        $this->assertSame(0, RequestEmail::query()->count());

        $this->assertSame(1, $this->owed());
        $this->assertNotSame($hash, $quote->refresh()->token_hash);
        $this->get($this->linkIn($this->mails()[0]['text']))->assertOk();
    }

    public function test_the_studio_can_send_the_invitation_again_when_it_could_not_be_sent(): void
    {
        $quote = $this->sentQuote();
        $request = $quote->request;
        $old = $this->quotePage($quote);
        RequestEmail::query()->where('marker', 'invitation:'.$quote->id)->update(['outcome' => 'failed']);

        $page = $this->actingAs($this->owner)->get('/studio/requests/'.$request->id)->assertOk()->viewData('page')['props']['request'];
        $this->assertSame('failed', $page['quote']['invitation']);

        $this->actingAs($this->owner)->post('/studio/requests/'.$request->id.'/quote/invite')->assertRedirect('/studio/requests/'.$request->id);

        $this->assertSame(['failed', 'sent'], RequestEmail::query()->where('kind', 'invitation')->orderBy('id')->pluck('outcome')->all());
        $this->get($this->linkIn($this->mails()[1]['text']))->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get($old)->assertNotFound();

        $page = $this->actingAs($this->owner)->get('/studio/requests/'.$request->id)->viewData('page')['props']['request'];
        $this->assertNull($page['quote']['invitation']);

        // A quote whose invitation went is not sent again by this: the link in her inbox stays good.
        $hash = $quote->refresh()->token_hash;
        $this->actingAs($this->owner)->post('/studio/requests/'.$request->id.'/quote/invite');
        $this->assertSame($hash, $quote->refresh()->token_hash);
        $this->assertCount(2, $this->mails());
    }

    // L5 ----------------------------------------------------------------------

    /** L5: the earlier quote was marked "replaced" and then the new one was never written. */
    public function test_a_replacement_that_never_followed_leaves_the_earlier_quote_withdrawn_and_the_requester_told(): void
    {
        $earlier = $this->sentQuote();
        $request = $earlier->request;
        $this->draftFor($request, ['price' => '220']);

        Quote::creating(function (): void {
            throw new RuntimeException('The new quote could not be written.');
        });

        try {
            app(Quotes::class)->send($request->refresh(), $this->owner);
            $this->fail('The write was to fail.');
        } catch (RuntimeException) {
        } finally {
            Quote::flushEventListeners();
        }

        $this->assertSame(1, Quote::query()->count());
        $this->assertCount(1, $this->mails(), 'only the first invitation so far');

        // She may be trying again: nothing is said to the requester at once.
        $this->assertSame(0, $this->owed());

        $this->travel(11)->minutes();
        $this->owed();

        $earlier->refresh();
        $this->assertSame(QuoteState::Withdrawn, $earlier->state, 'not "replaced by a newer quote": there is none');

        // The note follows on a later run, like any withdrawal's that never went.
        $this->travel(3)->minutes();
        $this->assertSame(1, $this->owed());
        $mails = $this->mails();
        $this->assertCount(2, $mails);
        $this->assertStringContainsString('withdrawn', $mails[1]['text']);
        $this->assertSame(['sent'], RequestEmail::query()->where('marker', 'withdrawn:'.$earlier->id)->pluck('outcome')->all());
    }

    public function test_a_replacement_that_did_follow_is_named_on_the_earlier_quote_even_if_the_process_stopped_before_saying_so(): void
    {
        $earlier = $this->sentQuote();
        $newer = $this->sentQuote($earlier->request->refresh(), ['price' => '220']);
        $this->assertSame(QuoteState::Replaced, $earlier->refresh()->state);
        DB::table('quotes')->where('id', $earlier->id)->update(['replaced_by_id' => null]);

        $this->travel(11)->minutes();
        $this->owed();

        $this->assertSame([QuoteState::Replaced, $newer->id], [$earlier->refresh()->state, $earlier->replaced_by_id]);
        $this->assertSame(0, RequestEmail::query()->where('kind', 'withdrawn')->count(), 'the new invitation said it; no note of withdrawal');
    }

    // L9 ----------------------------------------------------------------------

    /** L9: these emails were sent once, after the change, by the request that made it. */
    public function test_a_decline_a_withdrawal_and_a_cancellation_whose_email_never_went_are_emailed_by_the_run(): void
    {
        // Declined, and the process stopped before the email.
        $declined = $this->commissionRequest(['email' => 'declined@example.test']);
        $this->mailBreaks();

        try {
            $this->actingAs($this->owner)->withoutExceptionHandling()->post('/studio/requests/'.$declined->id.'/decline', ['message' => 'Not this year, I am sorry.']);
        } catch (RuntimeException) {
        }

        $this->assertSame('declined', $declined->refresh()->state->value);

        // Withdrawn, likewise.
        $quote = $this->sentQuote($this->commissionRequest(['email' => 'withdrawn@example.test']));
        $this->mailBreaks();

        try {
            app(Quotes::class)->withdraw($quote, $this->owner);
        } catch (RuntimeException) {
        }

        $this->assertSame(QuoteState::Withdrawn, $quote->refresh()->state);

        // An order cancelled by the studio, likewise.
        $order = $this->unpaidOrder(withPrint: false);
        DB::table('orders')->where('id', $order->id)->update(['email' => 'cancelled@example.test']);
        $this->mailBreaks();

        try {
            $this->actingAs($this->owner)->withoutExceptionHandling()->post('/studio/orders/'.$order->id.'/cancel');
        } catch (RuntimeException) {
        }

        $this->assertNotNull($order->refresh()->cancelled_at);
        $this->assertCount(1, $this->mails(), 'only the quote\'s invitation went');

        $this->travel(3)->minutes();
        $this->assertSame(3, $this->owed());

        $to = array_column(array_slice($this->mails(), 1), 'to');
        sort($to);
        $this->assertSame(['cancelled@example.test', 'declined@example.test', 'withdrawn@example.test'], $to);
        $declinedMail = collect($this->mails())->firstWhere('to', 'declined@example.test');
        $this->assertStringContainsString('Not this year, I am sorry.', $declinedMail['text']);

        $this->travel(3)->minutes();
        $this->assertSame(0, $this->owed(), 'each once');
    }

    public function test_the_run_owes_nothing_for_what_was_emailed_or_needs_no_email(): void
    {
        // An invitation that went; a buyer's own cancellation; a request closed without a word.
        $this->sentQuote();
        $order = $this->unpaidOrder(withPrint: false);
        $this->post('/order/'.$order->public_token.'/cancel');
        $closed = $this->commissionRequest();
        $this->actingAs($this->owner)->post('/studio/requests/'.$closed->id.'/close');
        $before = count($this->mails());

        $this->travel(3)->minutes();

        $this->assertSame(0, $this->owed());
        $this->assertCount($before, $this->mails());
    }

    public function test_the_scheduled_command_sends_what_is_owed(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);
        $this->mailBreaks();

        try {
            app(Quotes::class)->send($request, $this->owner);
        } catch (RuntimeException) {
        }

        $this->travel(3)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();

        $this->assertCount(1, $this->mails());
    }

    // L4 ----------------------------------------------------------------------

    /** L4: "Pay" on a quote being withdrawn asked the provider for a new payment page. */
    public function test_pay_opens_no_new_payment_page_for_a_quote_that_is_being_withdrawn(): void
    {
        $quote = $this->sentQuote();

        // Her first press: the provider does not answer, so no page is known yet.
        Control::script('open', Control::NO_ANSWER);
        $this->post($this->quotePage($quote).'/pay')->assertRedirect($this->quotePage($quote));
        $order = Order::query()->where('quote_id', $quote->id)->sole();
        $this->assertSame(CheckoutState::Starting, $this->checkoutOf($order)->state);

        // Cornelia withdraws; the provider cannot be asked, so it stays "being withdrawn".
        Control::script('open', Control::NO_ANSWER, null);
        app(Quotes::class)->withdraw($quote, $this->owner);
        $this->assertSame(QuoteState::BeingWithdrawn, $quote->refresh()->state);
        Control::behave();
        $this->app['auth']->forgetGuards();

        // The buyer presses "Pay" again, and now the provider would answer.
        $response = $this->post($this->quotePage($quote).'/pay');

        $response->assertRedirect($this->quotePage($quote));
        $this->assertSame(CheckoutState::Starting, $this->checkoutOf($order)->state, 'no page was opened for a quote that is over');
        $this->assertSame(0, DB::table('fake_gateway_checkouts')->count());
    }

    public function test_pay_still_leads_back_to_a_payment_page_that_was_already_open(): void
    {
        $quote = $this->sentQuote();
        $order = $this->startPayingQuote($quote);
        $page = (string) $this->checkoutOf($order)->page_url;

        Control::script('close', Control::UNREACHABLE, null);
        app(Quotes::class)->withdraw($quote, $this->owner);
        $this->assertSame(QuoteState::BeingWithdrawn, $quote->refresh()->state);
        Control::behave();
        $this->app['auth']->forgetGuards();

        $this->post($this->quotePage($quote).'/pay')->assertRedirect($page);
        $this->assertSame(1, Checkout::query()->count());
    }

    // L8 and the page after a request is sent ---------------------------------------

    /** L8: the requester's page linked to the paid order's page, which shows a name and a postal address. */
    public function test_the_requesters_page_does_not_link_to_the_paid_orders_page(): void
    {
        $quote = $this->sentQuote();
        $order = $this->payQuote($quote);
        $request = $quote->request->refresh();

        $response = $this->get('/request/'.$request->public_token)->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertSame('paid', $props['request']['state']);
        $this->assertArrayNotHasKey('orderHref', $props);
        $this->assertStringNotContainsString($order->public_token, (string) $response->getContent());
    }

    public function test_the_page_after_a_request_is_sent_is_not_stored_and_shows_its_link_once(): void
    {
        app(SiteSettings::class)->setMany([SettingKey::CommissionsEnabled->value => true]);
        $token = str_repeat('a', 64);

        $first = $this->withSession(['_flash' => ['old' => ['request.sent'], 'new' => []], 'request.sent' => '/request/'.$token])->get('/commissions')->assertOk();
        $this->assertSame('/request/'.$token, $first->viewData('page')['props']['form']['requestHref']);
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $first->headers->get('Referrer-Policy'));
        $this->assertFalse(session()->has('request.sent'), 'gone from the session once shown');

        // A session that kept it (flashed again by something in between) still shows it once only.
        $kept = $this->withSession(['request.sent' => '/request/'.$token])->get('/commissions')->assertOk();
        $this->assertSame('/request/'.$token, $kept->viewData('page')['props']['form']['requestHref']);
        $this->assertNull($this->get('/commissions')->viewData('page')['props']['form']['requestHref']);
    }
}
