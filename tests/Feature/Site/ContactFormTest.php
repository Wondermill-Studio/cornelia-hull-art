<?php

namespace Tests\Feature\Site;

use App\Enums\ActivityAction;
use App\Enums\SettingKey;
use App\Http\Controllers\Site\ContactController;
use App\Inquiries\InquiryStamp;
use App\Inquiries\InquiryText;
use App\Inquiries\ReceiveInquiry;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Inquiry;
use App\Models\Page;
use App\Models\User;
use App\Notifications\NewInquiry;
use App\Security\Allowance;
use App\Security\MailAllowance;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Site\MakesPublicPieces;
use Tests\Support\Site\WithoutBuiltFiles;
use Tests\TestCase;

/**
 * The public Contact form (D-146, D-147): what is accepted and stored, the
 * protections against abuse, that a hidden piece cannot be told from no
 * piece, and how the email to the studio is bounded.
 */
class ContactFormTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;
    use WithoutBuiltFiles;

    private const CONTACT_EMAIL = 'studio-inbox@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        Notification::fake();
        $this->publishContact();
        app(SiteSettings::class)->set(SettingKey::ContactEmail, self::CONTACT_EMAIL);
        // A page made long enough ago to send its form.
        $this->travelTo(now()->startOfSecond());
    }

    private function publishContact(): void
    {
        $contact = Page::query()->where('slug', 'contact')->firstOrFail();
        $contact->forceFill(['body' => '<p>Write to me.</p>'])->save();
        $contact->publish();
    }

    /**
     * A stamp from a page made $secondsAgo seconds ago.
     */
    private function stamp(int $secondsAgo = 60): string
    {
        return InquiryStamp::issue(now()->subSeconds($secondsAgo));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function send(array $overrides = [], string $from = '203.0.113.7'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $from])->post('/contact', [
            'name' => 'Vera Visitor',
            'email' => 'vera@example.test',
            'message' => "Hello,\nIs the heron still available?",
            'topic' => '',
            'started' => $this->stamp(),
            'piece' => '',
            ...$overrides,
        ]);
    }

    // The page ---------------------------------------------------------------

    public function test_the_contact_page_and_its_form_exist_only_while_the_page_is_on_the_site(): void
    {
        $this->get('/contact')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/contact')
            ->where('form.action', '/contact')
            ->where('form.sent', false)
            ->where('form.limits', ['name' => 100, 'email' => 254, 'message' => 3000])
            ->where('asking', null)
        );

        Page::query()->where('slug', 'contact')->firstOrFail()->unpublish();

        $this->get('/contact')->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('site/not-found'));
        $this->send()->assertNotFound();
        $this->assertSame(0, Inquiry::query()->count());
        Notification::assertNothingSent();
    }

    /**
     * The form is checked only once the page is known to be there: a form
     * that would be refused is "not found" too, not sent back with errors.
     */
    public function test_posting_while_contact_is_off_the_site_is_not_found_whatever_is_sent(): void
    {
        Page::query()->where('slug', 'contact')->firstOrFail()->unpublish();
        $unknown = $this->post('/no-such-page', []);
        $unknown->assertNotFound();

        foreach ([
            'a form that would pass' => [],
            'a form that fails its checks' => ['email' => 'not-an-address'],
            'a form with the hidden field filled in' => ['topic' => 'x'],
            'a form with no stamp' => ['started' => ''],
        ] as $what => $overrides) {
            $response = $this->send($overrides);

            $this->assertSame(404, $response->getStatusCode(), $what);
            $response->assertSessionHasNoErrors()->assertInertia(fn (Assert $page) => $page->component('site/not-found'));
            $this->assertSame($unknown->headers->get('Content-Type'), $response->headers->get('Content-Type'), $what);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/contact', [])->assertNotFound()->assertSessionHasNoErrors();

        $this->assertSame(0, Inquiry::query()->count());
        $this->assertSame(0, Allowance::count(ReceiveInquiry::addressKey('203.0.113.7', 'posts')), 'and nothing is counted');
        Notification::assertNothingSent();
    }

    public function test_the_contact_page_says_nothing_about_who_is_signed_in(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'Olive Owner-Unique', 'email' => 'olive-unique@example.test']);

        $html = (string) $this->actingAs($owner)->get('/contact')->assertOk()->getContent();
        $this->assertStringNotContainsString('Olive Owner-Unique', $html);
        $this->assertStringNotContainsString('olive-unique', $html);
        $this->assertStringNotContainsString('/studio', $this->withoutBuiltFiles($html));

        $this->actingAs($owner)->post('/contact', [
            'name' => 'Vera Visitor', 'email' => 'vera@example.test', 'message' => 'Hello',
            'topic' => '', 'started' => $this->stamp(), 'piece' => '',
        ])->assertRedirect('/contact')->assertSessionHasNoErrors();

        $html = (string) $this->actingAs($owner)->get('/contact')->assertOk()->getContent();
        $this->assertStringNotContainsString('Olive Owner-Unique', $html);
        $this->assertStringNotContainsString('olive-unique', $html);
        $this->assertStringNotContainsString('/studio', $this->withoutBuiltFiles($html));
    }

    public function test_the_page_carries_a_stamp_that_the_form_accepts_after_a_moment(): void
    {
        $stamp = $this->get('/contact')->viewData('page')['props']['form']['started'];

        $this->assertSame(InquiryStamp::TOO_SOON, InquiryStamp::check($stamp));
        $this->travel(InquiryStamp::minSeconds())->seconds();
        $this->assertSame(InquiryStamp::VALID, InquiryStamp::check($stamp));
    }

    // Sending ------------------------------------------------------------------

    public function test_a_message_is_stored_as_plain_text_and_the_page_says_thank_you_once(): void
    {
        $this->send(['name' => "  Vera \n Visitor ", 'email' => ' vera@example.test '])
            ->assertRedirect('/contact')
            ->assertSessionHasNoErrors();

        $inquiry = Inquiry::query()->sole();
        $this->assertSame('Vera Visitor', $inquiry->name);
        $this->assertSame('vera@example.test', $inquiry->email);
        $this->assertSame("Hello,\nIs the heron still available?", $inquiry->message);
        $this->assertNull($inquiry->artwork_id);
        $this->assertNull($inquiry->handled_at);

        $this->get('/contact')->assertInertia(fn (Assert $page) => $page->where('form.sent', true));
        $this->get('/contact')->assertInertia(fn (Assert $page) => $page->where('form.sent', false));
    }

    public function test_nothing_about_the_visitor_is_stored_but_what_was_typed(): void
    {
        $this->send(from: '198.51.100.99');

        $row = (array) DB::table('inquiries')->sole();
        $this->assertEqualsCanonicalizing(['id', 'name', 'email', 'message', 'artwork_id', 'handled_at', 'created_at', 'updated_at'], array_keys($row));

        // The limit's key is a keyed hash of the address, never the address.
        $this->assertStringNotContainsString('198.51.100.99', ReceiveInquiry::addressKey('198.51.100.99'));
        $this->assertSame(1, Allowance::count(ReceiveInquiry::addressKey('198.51.100.99')));
        $this->assertSame(0, DB::table('cache')->where('key', 'like', '%198.51.100.99%')->count());
        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    public function test_markup_in_a_message_is_kept_as_the_characters_typed_and_escaped_when_shown(): void
    {
        $nasty = '<script>alert(1)</script> <img src=x onerror=alert(2)> [link](https://evil.example)';

        $this->send(['name' => 'Ann <b>Smith</b>', 'message' => $nasty])->assertRedirect('/contact');

        $inquiry = Inquiry::query()->sole();
        $this->assertSame('Ann <b>Smith</b>', $inquiry->name);
        $this->assertSame($nasty, $inquiry->message);

        // In the email: as text, never as markup or a working Markdown link.
        Notification::assertSentOnDemand(NewInquiry::class, function (NewInquiry $notification, array $channels, AnonymousNotifiable $notifiable) {
            $html = (string) $notification->toMail($notifiable)->render();

            $this->assertStringNotContainsString('<script>alert(1)', $html);
            $this->assertStringNotContainsString('<img src=x', $html);
            $this->assertStringNotContainsString('href="https://evil.example"', $html);
            $this->assertStringNotContainsString('<b>Smith</b>', $html);
            $this->assertStringContainsString('alert(1)', html_entity_decode($html));

            return true;
        });
    }

    public function test_control_and_direction_characters_are_removed_and_line_breaks_tidied(): void
    {
        $this->assertSame("One\n\nTwo\tthree\nFour", InquiryText::message("  One\r\n\r\n\r\n\r\nTwo\tthree \u{202E}\x07\rFour\n\n"));
        $this->assertSame('Vera Visitor', InquiryText::name("Vera\u{202E}\n\tVisitor\u{200B}"));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedFields(): array
    {
        return [
            'no name' => [['name' => '   '], 'name'],
            'a name that is not text' => [['name' => ['a', 'b']], 'name'],
            'a name too long' => [['name' => str_repeat('n', 101)], 'name'],
            'no email' => [['email' => ''], 'email'],
            'not an email address' => [['email' => 'vera at example'], 'email'],
            'two addresses' => [['email' => 'vera@example.test, other@example.test'], 'email'],
            'an address with a line break and a header' => [['email' => "vera@example.test\r\nBcc: other@example.test"], 'email'],
            'an address with a name around it' => [['email' => 'Vera <vera@example.test>'], 'email'],
            'a quoted part holding a comma and a second address' => [['email' => '"someone@elsewhere.test,x"@example.test'], 'email'],
            'a quoted part' => [['email' => '"vera visitor"@example.test'], 'email'],
            'a network address in brackets' => [['email' => 'vera@[127.0.0.1]'], 'email'],
            'a host that is a bare network address' => [['email' => 'vera@127.0.0.1'], 'email'],
            'a host without a dot' => [['email' => 'vera@localhost'], 'email'],
            'a semicolon' => [['email' => 'vera@example.test;other@example.test'], 'email'],
            'a second at sign' => [['email' => 'vera@other@example.test'], 'email'],
            'a comment' => [['email' => 'vera(comment)@example.test'], 'email'],
            'a space inside' => [['email' => 'vera visitor@example.test'], 'email'],
            'a dot at the end of the name' => [['email' => 'vera.@example.test'], 'email'],
            'a host label that starts with a hyphen' => [['email' => 'vera@-example.test'], 'email'],
            'a domain in its own script' => [['email' => 'vera@bücher.example'], 'email'],
            'a name outside ASCII' => [['email' => 'véra@example.test'], 'email'],
            'an address too long' => [['email' => str_repeat('a', 250).'@example.test'], 'email'],
            'no message' => [['message' => " \n "], 'message'],
            'a message too long' => [['message' => str_repeat('m', 3001)], 'message'],
            'a message that is not text' => [['message' => ['x']], 'message'],
            'a message stuffed with links' => [['message' => 'See https://a.example http://b.example and www.c.example'], 'message'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('refusedFields')]
    public function test_a_form_that_does_not_pass_is_refused_in_words_and_nothing_is_stored_or_sent(array $overrides, string $field): void
    {
        $this->send($overrides)
            ->assertRedirect('/contact')
            ->assertSessionHasErrors($field)
            ->assertSessionMissing(ContactController::SENT);

        $this->assertSame(0, Inquiry::query()->count());
        $this->assertSame(0, MailAllowance::sentToday());
        Notification::assertNothingSent();
    }

    /**
     * The address becomes the Reply-To of the email to the studio, so only
     * the plain shape is taken (InquiryText::isPlainEmailAddress).
     */
    public function test_ordinary_email_addresses_are_accepted_as_typed(): void
    {
        $ordinary = [
            'vera@example.test',
            'Vera.Visitor+art@mail.example.co.uk',
            "o'brien_42@sub-domain.example.test",
            'v@xn--bcher-kva.example',
        ];

        foreach ($ordinary as $index => $address) {
            $this->send(['email' => "  {$address} "], from: "203.0.113.{$index}")->assertSessionHasNoErrors();
        }

        $this->assertSame($ordinary, Inquiry::query()->orderBy('id')->pluck('email')->all());
        $this->assertFalse(InquiryText::isPlainEmailAddress("vera@example.test\n"), 'a line break at the end');
    }

    public function test_the_longest_allowed_values_and_two_links_are_accepted(): void
    {
        $this->send([
            'name' => str_repeat('n', 100),
            'message' => str_pad('See https://a.example and www.b.example ', 3000, 'm'),
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Inquiry::query()->count());
    }

    public function test_a_refused_form_goes_back_to_the_contact_page_it_came_from_not_the_previous_page(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron']);
        $this->get('/gallery');

        $this->send(['name' => '', 'piece' => $piece->slug])->assertRedirect('/contact?piece='.$piece->slug);
        $this->send(['name' => '', 'piece' => 'Not A Slug'])->assertRedirect('/contact');
    }

    public function test_a_theme_being_previewed_is_kept_through_sending_and_never_in_production(): void
    {
        $this->get('/contact?theme=alpine-dusk')->assertInertia(fn (Assert $page) => $page->where('form.action', '/contact?theme=alpine-dusk'));
        $this->get('/contact?theme=nonsense')->assertInertia(fn (Assert $page) => $page->where('form.action', '/contact'));

        $post = fn (array $fields) => $this->post('/contact?theme=alpine-dusk', [
            'name' => 'Vera Visitor', 'email' => 'vera@example.test', 'message' => 'Hello', 'topic' => '', 'started' => $this->stamp(), 'piece' => '', ...$fields,
        ]);

        $post(['name' => ''])->assertRedirect('/contact?theme=alpine-dusk');
        $post([])->assertRedirect('/contact?theme=alpine-dusk');

        $asked = Request::create('/contact?theme=alpine-dusk');
        $this->assertSame('alpine-dusk', ContactController::preview($asked));
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertNull(ContactController::preview($asked));
    }

    // The hidden field ---------------------------------------------------------

    public function test_a_form_with_the_hidden_field_filled_in_looks_sent_and_nothing_happens(): void
    {
        $real = $this->send();
        $trapped = $this->send(['topic' => 'Cheap watches', 'email' => 'bot@example.test'], from: '203.0.113.8');

        $this->assertSame($real->getStatusCode(), $trapped->getStatusCode());
        $this->assertSame($real->headers->get('Location'), $trapped->headers->get('Location'));
        $trapped->assertSessionHasNoErrors()->assertSessionHas(ContactController::SENT, true);

        $this->assertSame(1, Inquiry::query()->count(), 'only the real one');
        $this->assertSame(0, Allowance::count(ReceiveInquiry::addressKey('203.0.113.8')), 'not counted against anyone');
        Notification::assertSentOnDemandTimes(NewInquiry::class, 1);
    }

    public function test_the_hidden_field_still_has_to_pass_the_ordinary_checks_first(): void
    {
        // Validation runs first, so a careless program learns nothing from
        // the hidden field that the fields' own messages do not say.
        $this->send(['topic' => 'x', 'email' => 'nope'])->assertSessionHasErrors('email');
    }

    // The stamp ---------------------------------------------------------------

    public function test_a_form_sent_too_quickly_is_asked_to_send_again_and_keeps_its_stamp(): void
    {
        $stamp = $this->stamp(secondsAgo: InquiryStamp::minSeconds() - 1);

        $this->send(['started' => $stamp])->assertRedirect('/contact')->assertSessionHasErrors('form')->assertSessionMissing(ContactController::SENT);
        $this->get('/contact')->assertInertia(fn (Assert $page) => $page->where('form.sent', false));
        $this->assertSame(0, Inquiry::query()->count());
        $this->assertSame(0, Allowance::count(ReceiveInquiry::addressKey('203.0.113.7')), 'a form that is too quick uses up none of the hour');

        $this->travel(1)->seconds();
        $this->send(['started' => $stamp])->assertSessionHasNoErrors();
        $this->assertSame(1, Inquiry::query()->count());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableStamps(): array
    {
        return [
            'none' => [null],
            'empty' => [''],
            'not text' => [['1']],
            'made up' => ['1700000000.'.str_repeat('a', 64)],
            'a bare time' => ['1700000000'],
            'nonsense' => ['<script>'],
        ];
    }

    #[DataProvider('unusableStamps')]
    public function test_a_form_without_a_real_stamp_is_refused(mixed $stamp): void
    {
        $this->send(['started' => $stamp])->assertRedirect('/contact')->assertSessionHasErrors('started');

        $this->assertSame(0, Inquiry::query()->count());
    }

    public function test_a_stamp_cannot_be_changed_moved_into_the_future_or_used_when_too_old(): void
    {
        $stamp = $this->stamp();
        [$time, $signature] = explode('.', $stamp);

        $this->assertSame(InquiryStamp::VALID, InquiryStamp::check($stamp));
        $this->assertSame(InquiryStamp::UNUSABLE, InquiryStamp::check(((int) $time - 1000).'.'.$signature), 'an earlier time with the same signature');
        $this->assertSame(InquiryStamp::UNUSABLE, InquiryStamp::check(InquiryStamp::issue(now()->addMinute())), 'from the future');
        $this->assertSame(InquiryStamp::VALID, InquiryStamp::check(InquiryStamp::issue(now()->subSeconds(InquiryStamp::maxSeconds()))));
        $this->assertSame(InquiryStamp::UNUSABLE, InquiryStamp::check(InquiryStamp::issue(now()->subSeconds(InquiryStamp::maxSeconds() + 1))), 'too old');

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->assertSame(InquiryStamp::UNUSABLE, InquiryStamp::check($stamp), 'signed with another key');
    }

    // Limits -------------------------------------------------------------------

    public function test_one_network_address_may_send_five_messages_an_hour(): void
    {
        $this->assertSame(5, ReceiveInquiry::perAddressPerHour());

        for ($i = 1; $i <= 5; $i++) {
            $this->send(['message' => "Message {$i}"])->assertSessionHasNoErrors();
        }

        $this->send(['message' => 'Message 6'])->assertRedirect('/contact')->assertSessionHasErrors('form')->assertSessionMissing(ContactController::SENT);
        $this->assertSame(5, Inquiry::query()->count());

        // Someone else is not held up, and the hour passes.
        $this->send(['message' => 'From elsewhere'], from: '203.0.113.200')->assertSessionHasNoErrors();
        $this->travel(61)->minutes();
        $this->send(['message' => 'Message 7'])->assertSessionHasNoErrors();
        $this->assertSame(7, Inquiry::query()->count());
    }

    /**
     * Forms that are refused are counted too, so they cannot be sent
     * without end: a generous number an hour from one network address.
     */
    public function test_one_network_address_may_post_the_form_thirty_times_an_hour_whatever_it_holds(): void
    {
        $this->assertSame(30, ReceiveInquiry::postsPerAddressPerHour());
        config(['site.inquiries.per_address_per_hour' => 50]);
        $this->assertSame(50, ReceiveInquiry::postsPerAddressPerHour(), 'never fewer than the messages allowed');
        config(['site.inquiries.per_address_per_hour' => 5]);

        for ($i = 1; $i <= 10; $i++) {
            $this->send(['email' => 'nope'])->assertSessionHasErrors('email');
            $this->send(['started' => 'not-a-stamp'])->assertSessionHasErrors('started');
            $this->send(['topic' => 'x'])->assertSessionHas(ContactController::SENT, true);
        }

        // The thirty-first is told so honestly, whatever it holds, and
        // goes back to the page it came from.
        $piece = $this->publicPiece(['title' => 'Heron']);
        $this->send(['email' => 'nope', 'piece' => $piece->slug])
            ->assertRedirect('/contact?piece='.$piece->slug)
            ->assertSessionHasErrors(['form' => 'Several messages have been sent from your connection in the last hour, so this one was not sent. Please try again later.'])
            ->assertSessionDoesntHaveErrors('email');
        $this->send()->assertRedirect('/contact')->assertSessionHasErrors('form')->assertSessionMissing(ContactController::SENT);
        $this->assertSame(0, Inquiry::query()->count());

        // Someone else is not held up, and the hour passes.
        $this->send(from: '203.0.113.200')->assertSessionHasNoErrors();
        $this->travel(61)->minutes();
        $this->send()->assertSessionHasNoErrors();
        $this->assertSame(2, Inquiry::query()->count());
    }

    public function test_the_site_accepts_a_bounded_number_of_messages_a_day_whoever_sends_them(): void
    {
        config(['site.inquiries.per_day' => 3]);

        foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3'] as $from) {
            $this->send(from: $from)->assertSessionHasNoErrors();
        }

        $this->send(from: '203.0.113.4')->assertRedirect('/contact')->assertSessionHasErrors('form');
        $this->assertSame(3, Inquiry::query()->count());
        $this->assertSame(0, Allowance::count(ReceiveInquiry::addressKey('203.0.113.4')), 'her own hour is given back');

        $this->travel(25)->hours();
        $this->send(from: '203.0.113.4')->assertSessionHasNoErrors();
    }

    public function test_the_default_limits_are_the_documented_ones(): void
    {
        $this->assertSame(3, InquiryStamp::minSeconds());
        $this->assertSame(24 * 3600, InquiryStamp::maxSeconds());
        $this->assertSame(30, ReceiveInquiry::postsPerAddressPerHour());
        $this->assertSame(5, ReceiveInquiry::perAddressPerHour());
        $this->assertSame(100, ReceiveInquiry::perDay());
        $this->assertSame(20, MailAllowance::inquiryNoticesPerDay());
        $this->assertSame(40, MailAllowance::outsiderLimit());
    }

    // The piece asked about ------------------------------------------------------

    public function test_a_public_piece_can_be_asked_about_and_is_attached(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron at dawn']);

        $this->get('/contact?piece='.$piece->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('asking.title', 'Heron at dawn')
            ->where('asking.slug', $piece->slug)
            ->where('asking.href', '/artwork/'.$piece->slug)
            ->where('asking.image.alt', '')
            ->where('meta.canonical', rtrim((string) config('app.url'), '/').'/contact')
        );

        // Back to the same page, which thanks the visitor beside the piece.
        $this->send(['piece' => $piece->slug])->assertRedirect('/contact?piece='.$piece->slug);
        $this->assertSame($piece->id, Inquiry::query()->sole()->artwork_id);
        $this->get('/contact?piece='.$piece->slug)->assertInertia(fn (Assert $page) => $page->where('form.sent', true)->where('asking.title', 'Heron at dawn'));

        $this->get('/artwork/'.$piece->slug)->assertInertia(fn (Assert $page) => $page->where('askHref', '/contact?piece='.$piece->slug));
    }

    public function test_the_artwork_page_offers_no_question_while_contact_is_off_the_site(): void
    {
        $piece = $this->publicPiece();
        Page::query()->where('slug', 'contact')->firstOrFail()->unpublish();

        $this->get('/artwork/'.$piece->slug)->assertInertia(fn (Assert $page) => $page->where('askHref', null));
    }

    /**
     * What /contact answers for a piece's address, with the address taken
     * out: the status, the page's props (but for the stamp, which is new
     * each time) and where a sent form goes.
     *
     * @return array<string, mixed>
     */
    private function answerFor(string $piece): array
    {
        // A visitor of their own each time: no "sent" left from the last.
        $this->flushSession();
        $response = $this->get('/contact?piece='.$piece);
        $page = $response->viewData('page');
        unset($page['url'], $page['props']['form']['started']);

        $sent = $this->send(['piece' => $piece], from: '203.0.113.'.random_int(20, 250));
        $stored = Inquiry::query()->latest('id')->firstOrFail();

        return [
            'status' => $response->getStatusCode(),
            'page' => json_encode($page),
            'sent status' => $sent->getStatusCode(),
            'sent to' => str_replace($piece, '{address}', (string) $sent->headers->get('Location')),
            'errors' => session('errors')?->getBag('default')->toArray(),
            'attached' => $stored->artwork_id,
        ];
    }

    public function test_a_piece_that_is_not_public_is_exactly_as_no_piece_at_all(): void
    {
        config(['site.inquiries.per_day' => 1000]);
        $this->publicPiece(['title' => 'Something public']);
        $stones = ['category_id' => $this->collection('stones')->id];

        $draft = Artwork::factory()->create([...$stones, 'title' => 'Secret draft']);
        $this->photoOf($draft);
        $draft->forceFill(['slug' => 'secret-draft'])->saveQuietly();
        $archived = Artwork::factory()->archived()->create($stones);
        $this->photoOf($archived);
        $trashed = Artwork::factory()->published()->create($stones);
        $this->photoOf($trashed);
        $trashed->delete();
        $noPhoto = Artwork::factory()->published()->create($stones);

        $unknown = $this->answerFor('never-existed');
        $this->assertStringEndsWith('/contact?piece={address}', (string) $unknown['sent to']);
        $this->assertSame(200, $unknown['status']);
        $this->assertNull($unknown['attached']);
        $this->assertStringContainsString('"asking":null', (string) $unknown['page']);

        foreach ([
            'a draft' => 'secret-draft',
            'a hidden piece' => (string) $archived->slug,
            'a piece in the trash' => (string) $trashed->slug,
            'a piece with no photograph' => (string) $noPhoto->refresh()->slug,
        ] as $what => $slug) {
            $this->assertNotSame('', $slug);
            $this->assertSame($unknown, $this->answerFor($slug), "{$what} answers as an address that names nothing");
        }

        $this->assertStringNotContainsString('Secret draft', (string) $this->get('/contact?piece=secret-draft')->getContent());
    }

    // The email to the studio ------------------------------------------------------

    public function test_the_contact_address_is_told_by_a_queued_email_that_replies_to_the_visitor(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron at dawn']);

        $this->send(['piece' => $piece->slug, 'message' => "First line\n\nSecond *line*"]);

        Notification::assertSentOnDemand(NewInquiry::class, function (NewInquiry $notification, array $channels, AnonymousNotifiable $notifiable) {
            $this->assertSame(self::CONTACT_EMAIL, $notifiable->routes['mail']);
            $this->assertContains('Illuminate\Contracts\Queue\ShouldQueue', class_implements($notification));

            $mail = $notification->toMail($notifiable);
            $this->assertSame([['vera@example.test', 'Vera Visitor']], $mail->replyTo);
            $this->assertSame('A new message from a visitor to the '.config('app.name').' website', $mail->subject);

            $html = (string) $mail->render();
            $this->assertStringContainsString('Heron at dawn', $html);
            $this->assertStringContainsString('First line', $html);
            $this->assertStringContainsString('Second', $html);
            $this->assertStringNotContainsString('<em>line</em>', $html, 'Markdown in a message is not formatting');
            $this->assertStringContainsString('/studio/messages/'.$notification->inquiry->id, $html);

            return true;
        });

        $this->assertSame(1, MailAllowance::sentToday());
        Notification::assertNotSentTo(new AnonymousNotifiable, NewInquiry::class, fn ($n, $c, AnonymousNotifiable $to) => ($to->routes['mail'] ?? null) === 'vera@example.test');
    }

    public function test_without_a_contact_address_the_message_is_stored_and_no_email_is_counted(): void
    {
        app(SiteSettings::class)->set(SettingKey::ContactEmail, null);

        $this->send()->assertSessionHasNoErrors();

        $this->assertSame(1, Inquiry::query()->count());
        $this->assertSame(0, MailAllowance::sentToday());
        Notification::assertNothingSent();
    }

    public function test_emails_about_messages_stop_at_their_own_daily_number_and_the_messages_are_kept(): void
    {
        config(['site.inquiries.notices_per_day' => 2, 'site.inquiries.per_address_per_hour' => 50]);

        for ($i = 1; $i <= 4; $i++) {
            $this->send(['message' => "Message {$i}"])->assertRedirect('/contact')->assertSessionHasNoErrors();
        }

        $this->assertSame(4, Inquiry::query()->count(), 'every message is kept');
        Notification::assertSentOnDemandTimes(NewInquiry::class, 2);
        $this->assertSame(2, MailAllowance::sentToday(), 'a held email is not counted');

        // Said once in the activity log, with nothing of the visitor's in it.
        $held = ActivityLogEntry::query()->where('action', ActivityAction::EmailsHeldBack)->get();
        $this->assertCount(1, $held);
        $this->assertStringNotContainsString('Vera', $held[0]->summary);
        $this->assertStringNotContainsString('example.test', $held[0]->summary);
    }

    public function test_emails_about_messages_count_in_the_sites_ceiling_for_outsiders_and_stop_at_it(): void
    {
        config(['site.mail.outsider_daily_limit' => 3, 'site.inquiries.per_address_per_hour' => 50]);
        MailAllowance::sentByStudio(2);

        $this->send(['message' => 'Sent']);
        $this->send(['message' => 'Held']);

        $this->assertSame(2, Inquiry::query()->count());
        Notification::assertSentOnDemandTimes(NewInquiry::class, 1);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::EmailsHeldBack)->count());

        // The next day they go out again.
        $this->travel(25)->hours();
        $this->send(['message' => 'Tomorrow']);
        Notification::assertSentOnDemandTimes(NewInquiry::class, 2);
    }

    public function test_messages_cannot_use_up_the_emails_a_person_needs_to_sign_in(): void
    {
        config(['site.inquiries.per_address_per_hour' => 500, 'site.inquiries.per_day' => 500]);

        for ($i = 0; $i < 45; $i++) {
            $this->send();
        }

        $this->assertSame(45, Inquiry::query()->count());
        Notification::assertSentOnDemandTimes(NewInquiry::class, 20);
        $this->assertSame(20, MailAllowance::sentToday());
        $this->assertLessThan(MailAllowance::outsiderLimit(), MailAllowance::sentToday());
    }
}
