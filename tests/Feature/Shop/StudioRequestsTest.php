<?php

namespace Tests\Feature\Shop;

use App\Enums\ActivityAction;
use App\Enums\QuoteState;
use App\Enums\RequestState;
use App\Enums\SettingKey;
use App\Enums\UserRole;
use App\Http\Controllers\Studio\RequestController;
use App\Models\ActivityLogEntry;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Models\RequestEmail;
use App\Models\User;
use App\Notifications\Shop\Requests\QuoteInvitation;
use App\Notifications\Shop\Requests\QuoteWithdrawn;
use App\Notifications\Shop\Requests\RequestDeclined;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Orders\OrderEmails;
use App\Shop\Requests\RemoveRequesterDetails;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Site\WithoutBuiltFiles;
use Tests\TestCase;

/**
 * Requests in the studio (work package 7, part B): the list and one
 * request, her note, the quote from draft to sent, withdrawing, declining
 * and closing, the history in sentences, and who may do any of it. All
 * through the real routes.
 */
class StudioRequestsTest extends TestCase
{
    use MakesRequests;
    use RefreshDatabase;
    use RunsTheShop;
    use WithoutBuiltFiles;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->openTheShop();
        $this->owner = User::factory()->owner()->create(['name' => 'Cornelia']);
        $this->travelTo(now()->startOfSecond());
    }

    /**
     * @return array<string, mixed>
     */
    private function screen(PieceRequest $request): array
    {
        return $this->actingAs($this->owner)->get('/studio/requests/'.$request->id)->assertOk()->viewData('page')['props']['request'];
    }

    /**
     * What the request's page was told came of the action.
     *
     * @return array{type: string, message: string, copy?: string}|null
     */
    private function answerOn(TestResponse $response): ?array
    {
        $page = $response->viewData('page');

        return $page['flash'][RequestController::ANSWER] ?? $page['props']['flash'][RequestController::ANSWER] ?? null;
    }

    // Who may ----------------------------------------------------------------

    public function test_requests_and_quotes_are_for_owners_and_administrators_through_every_route(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);
        $id = $request->id;

        $routes = [
            ['get', '/studio/requests'],
            ['get', "/studio/requests/{$id}"],
            ['put', "/studio/requests/{$id}/note", ['note' => 'x', 'was' => '']],
            ['put', "/studio/requests/{$id}/quote", $this->quoteForm()],
            ['delete', "/studio/requests/{$id}/quote"],
            ['post', "/studio/requests/{$id}/quote/send"],
            ['post', "/studio/requests/{$id}/quote/withdraw"],
            ['post', "/studio/requests/{$id}/decline", ['message' => 'No']],
            ['post', "/studio/requests/{$id}/close"],
            ['post', "/studio/requests/{$id}/reopen"],
        ];

        $before = PieceRequest::query()->findOrFail($id)->getAttributes();

        foreach ($routes as $route) {
            $this->{$route[0]}($route[1], $route[2] ?? [])->assertRedirect('/login');
        }

        foreach ([User::factory()->editor()->create(), User::factory()->create(), User::factory()->owner()->disabled()->create()] as $person) {
            foreach ($routes as $route) {
                [$method, $address] = $route;
                $response = $this->actingAs($person)->{$method}($address, $route[2] ?? []);
                $this->assertContains($response->getStatusCode(), [302, 403, 404], "{$method} {$address}");
                $this->assertNotSame(200, $response->getStatusCode());

                if ($response->getStatusCode() === 302) {
                    $this->assertStringNotContainsString('/studio/requests', (string) $response->headers->get('Location'));
                }
            }
        }

        $this->assertSame($before, PieceRequest::query()->findOrFail($id)->getAttributes(), 'nobody without the permission changed anything');
        $this->assertSame(0, Quote::query()->count());
        Notification::assertNothingSent();

        foreach ([UserRole::Owner, UserRole::Administrator] as $role) {
            $person = User::factory()->withRole($role)->create();
            $this->actingAs($person)->get('/studio/requests')->assertOk();
            $this->actingAs($person)->get("/studio/requests/{$id}")->assertOk();
        }

        // The menu shows Requests to those who may, and not to an editor.
        $this->assertTrue($this->actingAs($this->owner)->get('/studio')->viewData('page')['props']['auth']['permissions']['manageOrders']);
        $this->assertFalse($this->actingAs(User::factory()->editor()->create())->get('/studio')->viewData('page')['props']['auth']['permissions']['manageOrders']);
    }

    // The list ------------------------------------------------------------------

    public function test_the_list_puts_what_waits_for_her_first_and_says_what_to_do_next(): void
    {
        $this->actingAs($this->owner)->get('/studio/requests')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('studio/requests/index')->where('hasAny', false)->where('requests', []));

        $quoted = $this->commissionRequest(['name' => 'Quoted Person', 'email' => 'q@example.test']);
        $this->sentQuote($quoted);
        $new = $this->seriesRequest(null, ['name' => 'New Person', 'email' => 'n@example.test']);
        $drafted = $this->commissionRequest(['name' => 'Drafted Person', 'email' => 'd@example.test']);
        $this->draftFor($drafted);
        $declined = $this->commissionRequest(['name' => 'Declined Person', 'email' => 'x@example.test']);
        $this->actingAs($this->owner)->post("/studio/requests/{$declined->id}/decline");
        $paid = $this->commissionRequest(['name' => 'Paid Person', 'email' => 'p@example.test']);
        $this->payQuote($this->sentQuote($paid));

        $page = $this->actingAs($this->owner)->get('/studio/requests')->viewData('page')['props'];

        $this->assertSame(['New Person', 'Drafted Person', 'Quoted Person'], array_column($page['requests'], 'name'));
        $this->assertSame(['new', 'draft', 'quoted'], array_column(array_column($page['requests'], 'status'), 'key'));
        $this->assertSame(2, $page['toDo']);
        $this->assertSame('open', $page['show']);
        $this->assertSame('Made to order', $page['requests'][0]['kindLabel']);
        $this->assertSame('Farmyard Animals, Sheep × 2', $page['requests'][0]['what']);
        $this->assertSame('Read it and write to them by email if you need to. Then write a quote, or decline.', $page['requests'][0]['status']['next']);
        $this->assertSame('Quote sent, not paid yet', $page['requests'][2]['status']['label']);

        $done = $this->actingAs($this->owner)->get('/studio/requests?show=done')->viewData('page')['props'];
        $this->assertSame(['Paid Person', 'Declined Person'], array_column($done['requests'], 'name'));
        $this->assertSame(['paid', 'declined'], array_column(array_column($done['requests'], 'status'), 'key'));

        $this->assertCount(5, $this->actingAs($this->owner)->get('/studio/requests?show=all')->viewData('page')['props']['requests']);
        $this->assertSame('open', $this->actingAs($this->owner)->get('/studio/requests?show=nonsense')->viewData('page')['props']['show']);
    }

    // One request ---------------------------------------------------------------

    public function test_a_request_shows_what_was_asked_who_asked_and_a_quote_form_to_start_from(): void
    {
        $request = $this->seriesRequest();
        $screen = $this->screen($request);

        $this->assertSame('Request for a piece from “Farmyard Animals”', $screen['title']);
        $this->assertSame('new', $screen['status']['key']);
        $this->assertSame('Sam Seriesasker', $screen['name']);
        $this->assertSame('sam@example.test', $screen['email']);
        $this->assertSame('Your request for Farmyard Animals, Sheep × 2', $screen['mailSubject']);
        $this->assertSame('Two sheep, please, with black faces.', $screen['message']);
        $this->assertContains(['label' => 'How many', 'value' => '2'], $screen['asked']);
        $this->assertNull($screen['draft']);
        $this->assertNull($screen['quote']);
        $this->assertSame('170', $screen['suggested']['price'], 'two at the series\' price when they asked');
        $this->assertSame('15', $screen['suggested']['shipping'], 'the shop\'s own rate to start from');
        $this->assertSame(now()->addDays(14)->toDateString(), $screen['suggested']['valid_until']);
        $this->assertSame(['writeQuote' => true, 'replaces' => false, 'withdraw' => false, 'decline' => true, 'close' => true, 'reopen' => false], $screen['can']);
        $this->assertTrue($screen['canBePaid']);
        $this->assertSame(['The request arrived through the website.'], array_column($screen['history'], 'text'));

        $this->actingAs($this->owner)->get('/studio/requests/999999')->assertNotFound();
    }

    public function test_her_note_is_private_saved_on_save_and_not_over_someone_elses(): void
    {
        $request = $this->commissionRequest();

        $this->actingAs($this->owner)->put("/studio/requests/{$request->id}/note", ['note' => "Asked for photos.\r\nWaiting.", 'was' => ''])->assertRedirect("/studio/requests/{$request->id}");
        $this->assertSame("Asked for photos.\nWaiting.", $request->refresh()->private_notes);
        $this->assertSame('Commission request', ActivityLogEntry::query()->where('action', ActivityAction::RequestNoteSaved)->sole()->summary);

        // Someone else changed it meanwhile: hers is refused, theirs kept.
        $this->actingAs($this->owner)->put("/studio/requests/{$request->id}/note", ['note' => 'Mine', 'was' => 'Something older'])->assertSessionHasErrors('note');
        $this->assertSame("Asked for photos.\nWaiting.", $request->refresh()->private_notes);

        $this->actingAs($this->owner)->put("/studio/requests/{$request->id}/note", ['note' => str_repeat('a', 5001), 'was' => ''])->assertSessionHasErrors('note');

        // The requester's own page never shows it.
        $this->assertStringNotContainsString('Asked for photos', (string) json_encode($this->get('/request/'.$request->public_token)->viewData('page')));
    }

    public function test_a_quote_is_saved_as_a_draft_that_can_be_changed_and_discarded_and_nothing_is_sent(): void
    {
        $request = $this->commissionRequest();

        $this->actingAs($this->owner)->put("/studio/requests/{$request->id}/quote", $this->quoteForm(['price' => '', 'description' => '']))->assertSessionHasNoErrors();

        $screen = $this->screen($request);
        $this->assertSame('draft', $screen['status']['key']);
        $this->assertSame('A heron on a river stone', $screen['draft']['title']);
        $this->assertSame('', $screen['draft']['price'], 'an unfinished quote can be saved');
        $this->assertSame(0, Quote::query()->count());

        $this->actingAs($this->owner)->put("/studio/requests/{$request->id}/quote", $this->quoteForm(['price' => '1,250.5']))->assertSessionHasNoErrors();
        $this->assertSame('1250.50', $this->screen($request)['draft']['price']);

        foreach ([['price' => 'lots'], ['price' => '-5'], ['shipping' => 'x'], ['valid_until' => 'tomorrow'], ['valid_until' => now()->addYears(2)->toDateString()], ['title' => str_repeat('t', 300)]] as $bad) {
            $this->actingAs($this->owner)->put("/studio/requests/{$request->id}/quote", $this->quoteForm($bad))->assertSessionHasErrors(array_key_first($bad));
        }

        $this->actingAs($this->owner)->delete("/studio/requests/{$request->id}/quote")->assertRedirect();
        $this->assertNull($request->refresh()->draft);
        $this->assertSame('new', $this->screen($request)['status']['key']);

        Notification::assertNothingSent();
        $this->assertSame(0, Quote::query()->count());
    }

    public function test_send_to_the_buyer_saves_what_the_form_holds_sends_it_once_and_shows_the_quote_as_sent(): void
    {
        $request = $this->commissionRequest();

        // An unfinished form is refused with its fields named, and nothing is sent.
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/send", $this->quoteForm(['price' => '']))->assertSessionHasErrors(['price' => 'Give the price.']);
        $this->assertSame(0, Quote::query()->count());

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/send", $this->quoteForm(['price' => '95']))->assertRedirect("/studio/requests/{$request->id}")->assertSessionHasNoErrors();

        $quote = Quote::query()->sole();
        $this->assertSame(9500, $quote->price_cents);
        Notification::assertSentTo($request, QuoteInvitation::class);

        $screen = $this->screen($request);
        $this->assertSame('quoted', $screen['status']['key']);
        $this->assertNull($screen['draft']);
        $this->assertSame('sent', $screen['quote']['state']);
        $this->assertSame('Waiting to be paid', $screen['quote']['stateLabel']);
        $this->assertSame('$107.50', $screen['quote']['total']);
        $this->assertNull($screen['quote']['opened']);
        $this->assertFalse($screen['quote']['paying']);
        $this->assertSame(['writeQuote' => true, 'replaces' => true, 'withdraw' => true, 'decline' => false, 'close' => false, 'reopen' => false], $screen['can']);
        $this->assertStringNotContainsString($quote->token_hash, (string) json_encode($screen));

        // Pressed again with nothing new: nothing is sent a second time.
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/send")->assertRedirect();
        $this->assertSame(1, Quote::query()->count());
        Notification::assertSentTimes(QuoteInvitation::class, 1);
    }

    public function test_the_screen_shows_when_the_buyer_opened_the_quote_started_paying_and_paid(): void
    {
        $request = $this->commissionRequest();
        $quote = $this->sentQuote($request);

        $this->get($this->quotePage($quote));
        $this->assertNotNull($this->screen($request)['quote']['opened']);

        $order = $this->startPayingQuote($quote);
        $this->assertTrue($this->screen($request)['quote']['paying']);

        $this->deliver(Control::pay($this->referenceOf($order), Control::madeUpBuyer()))->assertOk();

        $screen = $this->screen($request);
        $this->assertSame('paid', $screen['status']['key']);
        $this->assertSame('The buyer has paid. The order is in Orders, to make and then send.', $screen['status']['next']);
        $this->assertSame(['number' => $order->number, 'url' => route('studio.orders.show', $order->id)], $screen['quote']['order']);
        $this->assertSame(['writeQuote' => false, 'replaces' => false, 'withdraw' => false, 'decline' => false, 'close' => false, 'reopen' => false], $screen['can']);
        $this->assertContains('The quote was paid: order '.$order->number.'.', array_column($screen['history'], 'text'));
        $this->assertContains('The quote’s page was opened for the first time.', array_column($screen['history'], 'text'));

        // Nothing more can be done to it through any route.
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/decline")->assertRedirect();
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/close")->assertRedirect();
        $this->actingAs($this->owner)->put("/studio/requests/{$request->id}/quote", $this->quoteForm())->assertRedirect();
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/withdraw")->assertRedirect();
        $request->refresh();
        $this->assertSame(RequestState::Quoted, $request->state);
        $this->assertNull($request->draft);
        $this->assertSame(QuoteState::Paid, $quote->refresh()->state);
    }

    public function test_withdrawing_from_the_screen_says_what_became_of_it_in_each_case(): void
    {
        $request = $this->commissionRequest();
        $quote = $this->sentQuote($request);
        $order = $this->startPayingQuote($quote);
        Control::script('close', Control::UNREACHABLE, times: null);

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/withdraw")->assertRedirect("/studio/requests/{$request->id}");

        $screen = $this->screen($request);
        $this->assertSame('being_withdrawn', $screen['status']['key']);
        $this->assertSame('Quote being withdrawn', $screen['status']['label']);
        $this->assertTrue($screen['status']['toDo']);
        $this->assertSame(['writeQuote' => false, 'replaces' => false, 'withdraw' => true, 'decline' => false, 'close' => false, 'reopen' => false], $screen['can']);
        $this->assertContains('The quote was closed to new payments. A payment page open for it could not be closed at once.', array_column($screen['history'], 'text'));

        Control::behave();
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/withdraw")->assertRedirect();

        $screen = $this->screen($request);
        // Once it is finished, the history no longer says it is waiting.
        $this->assertNotContains('The quote was closed to new payments. A payment page open for it could not be closed at once.', array_column($screen['history'], 'text'));
        $this->assertSame('withdrawn', $screen['status']['key']);
        $this->assertSame('withdrawn', $screen['quote']['state']);
        $this->assertSame(['writeQuote' => true, 'replaces' => false, 'withdraw' => false, 'decline' => true, 'close' => true, 'reopen' => false], $screen['can']);
        $this->assertContains('Cornelia withdrew the quote. It can no longer be paid.', array_column($screen['history'], 'text'));
        $this->assertContains('The person who asked was emailed that the quote was withdrawn.', array_column($screen['history'], 'text'));
        Notification::assertSentTimes(QuoteWithdrawn::class, 1);
        $this->assertNotNull($order->refresh()->cancelled_at);
    }

    public function test_replacing_from_the_screen_keeps_the_earlier_quote_in_the_list_of_earlier_ones(): void
    {
        $request = $this->commissionRequest();
        $this->sentQuote($request);

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/send", $this->quoteForm(['price' => '250']))->assertSessionHasNoErrors();

        $screen = $this->screen($request);
        $this->assertSame('quoted', $screen['status']['key']);
        $this->assertSame('$262.50', $screen['quote']['total']);
        $this->assertCount(1, $screen['earlier']);
        $this->assertSame('$192.50', $screen['earlier'][0]['total']);
        $this->assertSame('Replaced by a newer quote', $screen['earlier'][0]['state']);
        $this->assertContains('Cornelia sent a quote to the person who asked, replacing the earlier one.', array_column($screen['history'], 'text'));
        $this->assertContains('Cornelia withdrew the earlier quote, to replace it.', array_column($screen['history'], 'text'));
    }

    // Declining and closing ------------------------------------------------------

    public function test_declining_emails_the_requester_with_her_message_and_is_final(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/decline", ['message' => str_repeat('n', 1001)])->assertSessionHasErrors('message');
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/decline", ['message' => " I am sorry: my year is full.\r\nPerhaps next spring. "])->assertRedirect("/studio/requests/{$request->id}");

        $request->refresh();
        $this->assertSame(RequestState::Declined, $request->state);
        $this->assertNotNull($request->declined_at);
        $this->assertSame("I am sorry: my year is full.\nPerhaps next spring.", $request->decline_note);
        $this->assertNull($request->draft, 'the unsent quote went with it');
        Notification::assertSentTo($request, RequestDeclined::class);
        $this->assertSame(OrderEmails::SENT, RequestEmail::query()->where('marker', 'declined:'.$request->id)->value('outcome'));
        $this->assertSame('Commission request', ActivityLogEntry::query()->where('action', ActivityAction::RequestDeclined)->sole()->summary);

        $screen = $this->screen($request);
        $this->assertSame('declined', $screen['status']['key']);
        $this->assertSame(['writeQuote' => false, 'replaces' => false, 'withdraw' => false, 'decline' => false, 'close' => false, 'reopen' => false], $screen['can']);

        // Her words are on the requester's page, as the email said them.
        $this->get('/request/'.$request->public_token)->assertInertia(fn (Assert $page) => $page
            ->where('request.state', 'declined')
            ->where('request.declineNote', "I am sorry: my year is full.\nPerhaps next spring.")
        );

        // Declined is final: no second email, no quote.
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/decline", ['message' => 'Again']);
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/reopen");
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/send", $this->quoteForm());
        Notification::assertSentTimes(RequestDeclined::class, 1);
        $this->assertSame(RequestState::Declined, $request->refresh()->state);
        $this->assertSame(0, Quote::query()->count());
    }

    public function test_a_request_with_an_open_quote_cannot_be_declined_or_closed_until_it_is_withdrawn(): void
    {
        $request = $this->commissionRequest();
        $quote = $this->sentQuote($request);

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/decline");
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/close");

        $this->assertSame(RequestState::Quoted, $request->refresh()->state);
        $this->assertSame(QuoteState::Sent, $quote->refresh()->state);
        Notification::assertNotSentTo($request, RequestDeclined::class);

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/withdraw");
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/close");

        $this->assertSame(RequestState::Closed, $request->refresh()->state);
    }

    public function test_closing_tells_the_requester_nothing_and_can_be_undone(): void
    {
        $request = $this->commissionRequest();

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/close")->assertRedirect();

        $request->refresh();
        $this->assertSame(RequestState::Closed, $request->state);
        $this->assertSame($this->owner->id, $request->closed_by);
        Notification::assertNothingSent();
        $this->assertSame('closed', $this->screen($request)['status']['key']);
        $this->assertTrue($this->screen($request)['can']['reopen']);
        $this->get('/request/'.$request->public_token)->assertInertia(fn (Assert $page) => $page->where('request.state', 'closed'));

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/reopen")->assertRedirect();

        $request->refresh();
        $this->assertSame(RequestState::Waiting, $request->state);
        $this->assertNull($request->closed_at);
        $this->assertSame(
            ['The request arrived through the website.', 'Cornelia closed the request without a quote.', 'Cornelia opened the request again.'],
            array_column($this->screen($request)['history'], 'text'),
        );
    }

    // Emails that did not go ------------------------------------------------------

    public function test_on_a_staging_site_the_screen_says_the_quote_was_not_emailed_and_shows_its_link_once(): void
    {
        config(['site.mail.only_to' => 'someone-else@example.test']);
        $request = $this->commissionRequest();

        $response = $this->actingAs($this->owner)->followingRedirects()->post("/studio/requests/{$request->id}/quote/send", $this->quoteForm());
        $answer = $this->answerOn($response);

        $this->assertNotNull($answer);
        $this->assertSame('warning', $answer['type']);
        $this->assertStringContainsString('its email was not sent', $answer['message']);
        $this->assertMatchesRegularExpression('#/quote/[A-Za-z0-9]{64}$#', $answer['copy']);
        $this->assertSame(OrderEmails::WITHHELD, RequestEmail::query()->where('kind', 'invitation')->value('outcome'));
        $this->assertContains('An email to the person who asked was withheld: this test site only writes to listed addresses. It was the quote, with its link to pay.', array_column($this->screen($request)['history'], 'text'));

        // The link works, and is not shown a second time.
        $this->get((string) parse_url($answer['copy'], PHP_URL_PATH))->assertOk();
        $again = $this->actingAs($this->owner)->get("/studio/requests/{$request->id}");
        $this->assertStringNotContainsString('/quote/', (string) json_encode($again->viewData('page')));
    }

    public function test_with_the_shop_off_a_quote_can_be_saved_but_not_sent_and_she_is_told_why(): void
    {
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);
        $request = $this->commissionRequest();

        $this->assertFalse($this->screen($request)['canBePaid']);
        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/send", $this->quoteForm())->assertRedirect();

        $this->assertSame(0, Quote::query()->count());
        $this->assertNotNull($request->refresh()->draft, 'what she wrote is kept');
        Notification::assertNothingSent();
    }

    // Retention ---------------------------------------------------------------

    public function test_the_requesters_details_can_be_removed_and_the_request_keeps_its_place(): void
    {
        $request = $this->commissionRequest();
        $quote = $this->sentQuote($request);
        $order = $this->payQuote($quote);
        $remove = app(RemoveRequesterDetails::class);

        $this->assertTrue($remove->from($request, $this->owner));
        $this->assertFalse($remove->from($request->refresh(), $this->owner), 'once');

        $request->refresh();
        $this->assertSame('', (string) $request->name);
        $this->assertSame('', (string) $request->email);
        $this->assertNotNull($request->requester_details_removed_at);
        $this->assertNull($request->routeNotificationForMail());
        // What was asked, the quote and the order stay.
        $this->assertNotSame('', (string) $request->message);
        $this->assertSame(QuoteState::Paid, $quote->refresh()->state);
        $this->assertSame($quote->id, $order->refresh()->quote_id);

        $screen = $this->screen($request);
        $this->assertTrue($screen['detailsRemoved']);
        $this->assertNull($screen['email']);
        $this->assertSame('Details removed', $screen['name']);
        $this->assertContains('Cornelia removed the name and email address of the person who asked from the request.', array_column($screen['history'], 'text'));
        $this->assertSame('Commission request', ActivityLogEntry::query()->where('action', ActivityAction::RequesterDetailsRemoved)->sole()->summary);
        $this->assertStringNotContainsString('rita', (string) json_encode($screen));

        // Her pages still work: the address is the secret, not her name.
        $this->get('/request/'.$request->public_token)->assertOk();
    }

    public function test_a_request_without_an_address_gets_a_link_to_copy_instead_of_an_email(): void
    {
        $request = $this->commissionRequest();
        app(RemoveRequesterDetails::class)->from($request, $this->owner);

        $response = $this->actingAs($this->owner)->followingRedirects()->post("/studio/requests/{$request->id}/quote/send", $this->quoteForm());
        $answer = $this->answerOn($response);

        $this->assertNotNull($answer);
        $this->assertMatchesRegularExpression('#/quote/[A-Za-z0-9]{64}$#', $answer['copy']);
        Notification::assertNothingSent();
        $this->assertSame(OrderEmails::NO_ADDRESS, RequestEmail::query()->where('kind', 'invitation')->value('outcome'));
    }

    public function test_sending_and_withdrawing_quotes_is_limited_per_person_and_a_refusal_changes_nothing(): void
    {
        config(['shop.quotes.sends_per_minute' => 2]);
        $request = $this->commissionRequest();
        $quote = $this->sentQuote($request);

        // Nothing to withdraw on a request with no quote: each press still counts.
        $other = $this->commissionRequest();
        $this->actingAs($this->owner)->post("/studio/requests/{$other->id}/quote/withdraw")->assertRedirect();
        $this->actingAs($this->owner)->post("/studio/requests/{$other->id}/quote/withdraw")->assertRedirect();

        $this->actingAs($this->owner)->post("/studio/requests/{$request->id}/quote/withdraw")->assertStatus(429);
        $this->assertSame(QuoteState::Sent, $quote->refresh()->state);
    }
}
