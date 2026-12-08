<?php

namespace Tests\Feature\Shop;

use App\Enums\SettingKey;
use App\Events\Shop\OrderPaid;
use App\Listeners\Shop\SendOrderEmails;
use App\Models\OrderAnnouncement;
use App\Models\OrderEmail;
use App\Models\RequestEmail;
use App\Notifications\Shop\NewPaidOrder;
use App\Notifications\Shop\OrderCancelled;
use App\Notifications\Shop\OrderConfirmed;
use App\Notifications\Shop\OrderNeedsYourAttention;
use App\Notifications\Shop\OrderRefunded;
use App\Notifications\Shop\OrderSent;
use App\Notifications\Shop\Requests\NewRequest;
use App\Notifications\Shop\Requests\QuoteInvitation;
use App\Notifications\Shop\Requests\QuoteWithdrawn;
use App\Notifications\Shop\Requests\RequestDeclined;
use App\Notifications\Shop\Requests\RequestReceived;
use App\Shop\Announcements;
use App\Shop\Orders\OrderEmails;
use App\Shop\Orders\OrderHistory;
use App\Shop\Requests\RequestEmails;
use App\Shop\Requests\RequestScreen;
use App\Support\SiteSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Shop\MakesOrders;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * An email that fails in the queue is not lost and is not called "sent"
 * (the review of Phase 5, M2, L7 and L10).
 *
 * - The emails are tried for most of a day, not three times in a row.
 * - One that fails for good says so in the order's, or the request's,
 *   history.
 * - The queued listener that makes an order's emails gives its
 *   announcement back when it fails for good, so the minute's run fires it
 *   again; not for ever.
 * - What waits in the queue with a link's token in it is encrypted.
 */
class EmailsThatFailTest extends TestCase
{
    use MakesOrders;
    use MakesRequests;
    use RefreshDatabase;
    use RunsTheShop;

    private const STUDIO = 'studio.contact@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop();
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => self::STUDIO]);
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function shopEmails(): array
    {
        return array_combine(
            $classes = [
                NewPaidOrder::class, OrderConfirmed::class, OrderRefunded::class, OrderCancelled::class, OrderSent::class, OrderNeedsYourAttention::class,
                NewRequest::class, RequestReceived::class, QuoteInvitation::class, QuoteWithdrawn::class, RequestDeclined::class,
            ],
            array_map(fn (string $class): array => [$class], $classes),
        );
    }

    /**
     * M2: three tries in a row, seconds apart, do not outlast a mail server that is down for an hour.
     *
     * @param  class-string  $class
     */
    #[DataProvider('shopEmails')]
    public function test_every_shop_email_is_tried_for_most_of_a_day_before_it_is_given_up(string $class): void
    {
        $email = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $job = new SendQueuedNotifications(new AnonymousNotifiable, $email, ['mail']);

        $this->assertGreaterThanOrEqual(6, (int) $job->tries, 'tries');
        $waits = (array) $job->backoff();
        $this->assertCount((int) $job->tries - 1, $waits, 'a wait before each further try');
        $this->assertGreaterThanOrEqual(12 * 3600, array_sum($waits), 'the waits together span at least half a day');
        $this->assertSame($waits, array_values(array_unique($waits)), 'each wait longer than the one before');
    }

    public function test_an_order_email_that_fails_for_good_says_so_in_the_orders_history(): void
    {
        Log::spy();
        $order = $this->paidOrder(withPrint: false);
        $emails = app(OrderEmails::class);

        $confirmation = new OrderConfirmed($order);
        $this->assertSame(OrderEmails::SENT, $emails->toBuyer($order, 'confirmed', 'test:buyer', $confirmation));
        $news = new NewPaidOrder($order);
        $this->assertSame(OrderEmails::SENT, $emails->toStudio($order, 'new_order', 'test:studio', $news, always: true));

        // The queue gives each up after its last try.
        (new SendQueuedNotifications($order, $confirmation, ['mail']))->failed(new RuntimeException('Connection refused by smtp.example.test for zq.marker@example.com'));
        (new SendQueuedNotifications(new AnonymousNotifiable, $news, ['mail']))->failed(new RuntimeException('Connection refused'));

        $this->assertSame('failed', OrderEmail::query()->where('marker', 'test:buyer')->value('outcome'));
        $this->assertSame('failed', OrderEmail::query()->where('marker', 'test:studio')->value('outcome'));

        $history = array_column(OrderHistory::of($order->refresh()), 'text');
        $this->assertContains('The site tried to email the buyer the order confirmation, but the email could not be sent. You can write to them yourself.', $history);
        $this->assertContains('The site tried to email the studio the news of the new order, but the email could not be sent.', $history);

        // Said in the log as an error, without the mail server's words (they may quote an address).
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'could not be sent')
            && ! str_contains(json_encode([$message, $context]), 'zq.marker'))->atLeast()->once();
    }

    public function test_a_request_email_that_fails_for_good_says_so_in_the_requests_history(): void
    {
        $request = $this->commissionRequest();
        $declined = new RequestDeclined($request);
        $this->assertSame(OrderEmails::SENT, app(RequestEmails::class)->fromStudio($request, 'declined', 'declined:'.$request->id, $declined));

        (new SendQueuedNotifications($request, $declined, ['mail']))->failed(new RuntimeException('Connection refused'));

        $row = RequestEmail::query()->where('marker', 'declined:'.$request->id)->sole();
        $this->assertSame('failed', $row->outcome);
        $this->assertSame('The site tried to email the requester that the request was declined, but the email could not be sent. You can write to them yourself.', RequestScreen::email($row));
    }

    /** M2: the announcement was marked delivered when the listener was only queued; a listener that then failed was lost. */
    public function test_a_listener_that_fails_in_the_queue_gives_its_announcement_back_and_the_emails_go_out_later(): void
    {
        $sync = Queue::getFacadeRoot();
        Queue::fake();
        $order = $this->paidOrder(withPrint: false);
        Announcements::deliverPending();
        $announcement = OrderAnnouncement::query()->where('order_id', $order->id)->sole();
        $this->assertNotNull($announcement->delivered_at, 'handed to the queue');
        $this->assertSame(0, OrderEmail::query()->count());

        // The queued listener is given up by the queue after its last try.
        (new CallQueuedListener(SendOrderEmails::class, 'paid', [new OrderPaid($order->id, $announcement->id)]))->failed(new RuntimeException('The database went away'));

        $announcement->refresh();
        $this->assertNull($announcement->delivered_at, 'not delivered after all');
        $this->assertTrue($announcement->retry_at?->isFuture(), 'and tried again later, not at once');

        // The minute's run fires it again once its time has come.
        Queue::swap($sync);
        $this->assertSame(0, Announcements::deliverPending(), 'not before its time');
        $this->travelTo($announcement->retry_at->addSecond());
        $this->assertSame(1, Announcements::deliverPending());

        $this->assertSame(['confirmed', 'new_order'], OrderEmail::query()->orderBy('kind')->pluck('kind')->all());
        $this->assertCount(2, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_an_announcement_is_not_given_back_for_ever_and_the_history_says_what_was_never_sent(): void
    {
        Log::spy();
        $sync = Queue::getFacadeRoot();
        Queue::fake();
        $order = $this->paidOrder(withPrint: false);
        Announcements::deliverPending();
        Queue::swap($sync);
        $announcement = OrderAnnouncement::query()->where('order_id', $order->id)->sole();
        DB::table('order_announcements')->where('id', $announcement->id)->update(['attempts' => Announcements::MAX_ATTEMPTS]);

        (new CallQueuedListener(SendOrderEmails::class, 'paid', [new OrderPaid($order->id, $announcement->id)]))->failed(new RuntimeException('Still away'));

        $this->assertNotNull($announcement->refresh()->delivered_at, 'given up: not fired again');
        $history = array_column(OrderHistory::of($order->refresh()), 'text');
        $this->assertContains('The site tried to email the buyer the order confirmation, but the email could not be sent. You can write to them yourself.', $history);
        $this->assertContains('The site tried to email the studio the news of the new order, but the email could not be sent.', $history);
        Log::shouldHaveReceived('error')->atLeast()->once();
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    /** L7: the studio's email said "The buyer has been sent a confirmation", which it cannot know. */
    public function test_the_studios_email_about_a_new_order_claims_nothing_about_the_buyers_confirmation(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $text = (string) (new NewPaidOrder($order))->toMail(new AnonymousNotifiable)->render();

        $this->assertStringNotContainsString('has been sent a confirmation', $text);
        $this->assertStringContainsString('The site sends the buyer a confirmation of its own; the order’s history in the studio says what became of it.', html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
    }

    /** L10: a quote's token is kept only as a hash, except in the queue, where it sat in plain text. */
    public function test_a_quotes_token_waits_in_the_queue_encrypted(): void
    {
        config(['queue.default' => 'database']);
        $quote = $this->sentQuote();
        $token = $this->quoteTokens[$quote->id];

        $payloads = DB::table('jobs')->pluck('payload')->implode("\n");
        $this->assertStringContainsString('QuoteInvitation', $payloads, 'the invitation is waiting in the queue');
        $this->assertStringNotContainsString($token, $payloads);
        $this->assertStringNotContainsString($token, stripslashes($payloads));
        $this->assertInstanceOf(ShouldBeEncrypted::class, (new \ReflectionClass(QuoteInvitation::class))->newInstanceWithoutConstructor());
    }

    /** L10: failed jobs were kept for ever. */
    public function test_failed_jobs_are_pruned_on_a_schedule(): void
    {
        $commands = array_map(fn ($event): string => (string) $event->command, app(Schedule::class)->events());

        $this->assertNotEmpty(array_filter($commands, fn (string $command): bool => str_contains($command, 'queue:prune-failed')), implode("\n", $commands));
    }
}
