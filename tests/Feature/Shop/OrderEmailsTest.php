<?php

namespace Tests\Feature\Shop;

use App\Enums\ActivityAction;
use App\Enums\AttentionReason;
use App\Enums\SettingKey;
use App\Events\Shop\OrderNeedsAttention;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderRefunded as OrderRefundedEvent;
use App\Listeners\Shop\SendOrderEmails;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\OrderAnnouncement;
use App\Models\OrderEmail;
use App\Models\Shipment;
use App\Notifications\Shop\OrderCancelled;
use App\Notifications\Shop\OrderSent;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Security\Allowance;
use App\Shop\Orders\OrderEmails;
use App\Shop\Orders\RemoveBuyerDetails;
use App\Shop\Orders\Sending;
use App\Support\SiteSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Support\Shop\MakesOrders;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The emails about orders (work package 5, part C): what each says and to
 * whom, that each is sent once however often its announcement is
 * delivered, their own daily ceiling, and what the order's history says
 * when one was not sent. Sent for real through the array mailer, so what
 * is read here is what would have left. Every buyer is made up.
 */
class OrderEmailsTest extends TestCase
{
    use MakesOrders;
    use RefreshDatabase;
    use RunsTheShop;

    private const STUDIO = 'studio.contact@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => self::STUDIO]);
        config(['app.name' => 'Cornelia Example Art']);
    }

    /**
     * Every email that left, oldest first.
     *
     * @return list<array{to: string, subject: string, text: string, html: string, replyTo: list<string>}>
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
                'html' => (string) $email->getHtmlBody(),
                'replyTo' => array_map(fn ($address): string => $address->getAddress(), $email->getReplyTo()),
            ];
        }

        return $mails;
    }

    private function forget(): void
    {
        Mail::mailer()->getSymfonyTransport()->flush();
    }

    /** @return list<string> */
    private function history(Order $order): array
    {
        return array_column($this->studioOrder($order)['history'], 'text');
    }

    public function test_a_paid_order_is_confirmed_to_its_buyer_and_announced_to_the_studio(): void
    {
        $order = $this->paidOrder();
        $mails = $this->mails();

        $this->assertSame([self::STUDIO, 'zq.marker@example.com'], array_column($mails, 'to'));
        [$studio, $buyer] = $mails;

        // To the studio: who, what and how much, and a link; the address stays in the studio.
        $this->assertSame('A new order on the Cornelia Example Art website: '.$order->number, $studio['subject']);
        $this->assertStringContainsString('Zephyrine Quillfeather has paid $225.00 for order '.$order->number, $studio['text']);
        $this->assertStringContainsString('Heron at Dusk (Original): $120.00', $studio['text']);
        $this->assertStringContainsString('2 × Heron at Dusk (Print, A4): $90.00', $studio['text']);
        $this->assertStringContainsString('/studio/orders/'.$order->id, $studio['text']);
        $this->assertStringContainsString('/studio/orders/'.$order->id, $studio['html']);

        foreach (['77 Marker Lane', 'Markerville', '99901', 'zq.marker', $order->public_token] as $private) {
            $this->assertStringNotContainsString($private, $studio['text'].$studio['html']);
        }

        // To the buyer: the order, what happens next, her page, and where a reply goes.
        $this->assertSame('Your order '.$order->number.' from Cornelia Example Art', $buyer['subject']);
        $this->assertStringContainsString('Hello Zephyrine Quillfeather,', $buyer['text']);
        $this->assertStringContainsString('Thank you for your order. Your payment has arrived', $buyer['text']);
        $this->assertStringContainsString('Heron at Dusk (Original): $120.00', $buyer['text']);
        $this->assertStringContainsString('Shipping: $15.00', $buyer['text']);
        $this->assertStringContainsString('Total paid: $225.00', $buyer['text']);
        $this->assertStringContainsString('77 Marker Lane', $buyer['text']);
        $this->assertStringContainsString('Markerville, OR 99901', $buyer['text']);
        $this->assertStringContainsString('/order/'.$order->public_token, $buyer['text']);
        $this->assertStringContainsString('/order/'.$order->public_token, $buyer['html']);
        $this->assertStringContainsString('Sent by the Cornelia Example Art website', $buyer['text']);
        $this->assertSame([self::STUDIO], $buyer['replyTo']);
        $this->assertStringNotContainsString('/studio/', $buyer['text'].$buyer['html']);

        foreach ($mails as $mail) {
            $this->assertNotSame('', trim($mail['text']), 'a plain-text part');
            $this->assertNotSame('', trim($mail['html']), 'an HTML part');
            $this->assertStringNotContainsStringIgnoringCase('stripe', $mail['text']);
        }

        $history = $this->history($order);
        $this->assertContains('The studio was emailed the news of the new order.', $history);
        $this->assertContains('The buyer was emailed the order confirmation.', $history);
    }

    public function test_an_announcement_delivered_again_and_again_sends_each_email_once(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $this->assertCount(2, $this->mails());
        $announcement = OrderAnnouncement::query()->where('order_id', $order->id)->orderBy('id')->firstOrFail();
        $listener = app(SendOrderEmails::class);

        $listener->paid(new OrderPaid($order->id, $announcement->id));
        $listener->paid(new OrderPaid($order->id, $announcement->id));

        $this->assertCount(2, $this->mails());
        $this->assertSame(2, OrderEmail::query()->where('order_id', $order->id)->count());
        $this->assertSame(
            ['announcement:'.$announcement->id.':buyer', 'announcement:'.$announcement->id.':studio'],
            OrderEmail::query()->orderBy('marker')->pluck('marker')->all(),
        );
    }

    public function test_the_listener_is_queued_and_shrugs_at_an_order_that_is_gone_or_not_paid(): void
    {
        $listener = app(SendOrderEmails::class);
        $this->assertInstanceOf(ShouldQueue::class, $listener);

        $unpaid = $this->unpaidOrder(withPrint: false);
        $listener->paid(new OrderPaid($unpaid->id, 1));
        $listener->paid(new OrderPaid(999999, 2));
        $listener->refunded(new OrderRefundedEvent(999999, 3));
        $listener->needsAttention(new OrderNeedsAttention(999999, AttentionReason::Other, 4));

        $this->assertSame([], $this->mails());
        $this->assertSame(0, OrderEmail::query()->count());
    }

    public function test_a_refund_is_told_to_the_buyer_in_part_and_in_full_and_not_to_the_studio(): void
    {
        $order = $this->paidOrder();
        $this->forget();

        $this->deliver(Control::refund($this->referenceOf($order), 4500))->assertOk();
        $part = $this->mails();
        $this->assertSame(['zq.marker@example.com'], array_column($part, 'to'));
        $this->assertSame('A refund for your order '.$order->number, $part[0]['subject']);
        $this->assertStringContainsString('$45.00 of the $225.00 you paid for order '.$order->number.' has been returned to you.', $part[0]['text']);
        $this->assertStringContainsString('It can take several days to show', $part[0]['text']);

        $this->forget();
        $this->deliver(Control::refund($this->referenceOf($order)))->assertOk();
        $full = $this->mails();
        $this->assertSame(['zq.marker@example.com'], array_column($full, 'to'));
        $this->assertStringContainsString('Your payment of $225.00 for order '.$order->number.' has been returned in full.', $full[0]['text']);

        $this->assertSame(2, OrderEmail::query()->where('kind', 'refunded')->count());
        $this->assertContains('The buyer was emailed the news of the refund.', $this->history($order->refresh()));
    }

    public function test_the_studio_is_told_in_plain_words_when_an_order_needs_attention(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $this->forget();

        $this->deliver(Control::dispute($this->referenceOf($order)))->assertOk();
        $this->assertSame(AttentionReason::Disputed, $order->refresh()->attention_reason);

        $mails = $this->mails();
        $this->assertSame([self::STUDIO], array_column($mails, 'to'));
        $mail = $mails[0];
        $this->assertSame('Order '.$order->number.' needs your attention', $mail['subject']);
        $this->assertStringContainsString('Order '.$order->number.', from Zephyrine Quillfeather, needs a person to look at it.', $mail['text']);
        $this->assertStringContainsString('What happened:', $mail['text']);
        $this->assertStringContainsString('What the site did:', $mail['text']);
        $this->assertStringContainsString('What to do:', $mail['text']);
        $this->assertStringContainsString('1. ', $mail['text']);
        $this->assertStringContainsString('/studio/orders/'.$order->id, $mail['text']);

        foreach (['77 Marker Lane', 'Markerville', 'zq.marker', $order->public_token, 'stripe', 'webhook'] as $private) {
            $this->assertStringNotContainsStringIgnoringCase($private, $mail['text'].$mail['html']);
        }

        $this->assertContains('The studio was emailed the news that the order needs attention.', $this->history($order));
    }

    public function test_the_sent_email_names_the_parcel_its_carrier_and_its_tracking_number(): void
    {
        $order = $this->paidOrder();
        $this->forget();

        app(Sending::class)->markSent($order, $order->items->modelKeys(), 'USPS', '9400 1000 0000', true, $this->administrator());

        $mails = $this->mails();
        $this->assertSame(['zq.marker@example.com'], array_column($mails, 'to'));
        $this->assertSame('Your order '.$order->number.' has been sent', $mails[0]['subject']);
        $this->assertStringContainsString('Your order '.$order->number.' is on its way to you.', $mails[0]['text']);
        $this->assertStringContainsString('Heron at Dusk (Original)', $mails[0]['text']);
        $this->assertStringContainsString('2 × Heron at Dusk (Print, A4)', $mails[0]['text']);
        $this->assertStringContainsString('Sent with: USPS', $mails[0]['text']);
        $this->assertStringContainsString('Tracking number: 9400 1000 0000', $mails[0]['text']);
        $this->assertStringContainsString('/order/'.$order->public_token, $mails[0]['text']);
        $this->assertSame([self::STUDIO], $mails[0]['replyTo']);
        $this->assertNotNull(Shipment::query()->sole()->buyer_told_at);
        $this->assertContains('The buyer was emailed the news that the order was sent.', $this->history($order->refresh()));
    }

    /**
     * The history said "the order was sent" after the first of two
     * parcels, though the email said that part of it was.
     */
    public function test_the_history_says_whether_part_the_rest_or_all_of_the_order_was_sent(): void
    {
        $order = $this->paidOrder();
        $this->forget();
        [$first, $second] = $order->items->modelKeys();

        app(Sending::class)->markSent($order, [$first], 'USPS', '9400 1', true, $this->administrator());
        $this->assertStringContainsString('Part of your order', $this->mails()[0]['subject']);
        $history = $this->history($order->refresh());
        $this->assertContains('The buyer was emailed the news that part of the order was sent.', $history);
        $this->assertNotContains('The buyer was emailed the news that the order was sent.', $history);

        $this->forget();
        app(Sending::class)->markSent($order->refresh(), [$second], 'USPS', '9400 2', true, $this->administrator());
        $this->assertStringContainsString('The rest of your order', $this->mails()[0]['subject']);
        $history = $this->history($order->refresh());
        $this->assertContains('The buyer was emailed the news that part of the order was sent.', $history, 'what was said of the first parcel stays as it was');
        $this->assertContains('The buyer was emailed the news that the rest of the order was sent.', $history);
        $this->assertNotContains('The buyer was emailed the news that the order was sent.', $history);
    }

    public function test_the_cancelled_email_is_short_and_says_nothing_was_charged(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $mail = (new OrderCancelled($order))->toMail($order);
        $text = implode("\n", array_map(strval(...), [...$mail->introLines, ...$mail->outroLines]));

        $this->assertSame('Your order '.$order->number.' was cancelled', $mail->subject);
        $this->assertStringContainsString('had not been paid for, and it has been cancelled. Nothing was charged.', $text);
        $this->assertNull($mail->actionUrl);
    }

    public function test_emails_to_buyers_stop_at_their_own_daily_number_while_the_studio_still_hears_of_every_paid_order(): void
    {
        config(['shop.mail.per_day' => 3]);
        Log::spy();

        // Each paid order is two emails: the second order's confirmation is one too many.
        $first = $this->paidOrder(withPrint: false);
        $second = $this->paidOrder(withPrint: false);
        $this->assertSame([self::STUDIO, 'zq.marker@example.com', self::STUDIO], array_column($this->mails(), 'to'));
        $this->assertSame(OrderEmails::SENT, OrderEmail::query()->where('order_id', $first->id)->where('recipient', 'buyer')->value('outcome'));
        $this->assertSame(OrderEmails::HELD_BACK, OrderEmail::query()->where('order_id', $second->id)->where('recipient', 'buyer')->value('outcome'));

        $third = $this->paidOrder(withPrint: false);
        $this->assertSame([self::STUDIO], array_column(array_slice($this->mails(), 3), 'to'), 'the studio is always told of a paid order, whatever the day\'s number');
        $this->assertSame(OrderEmails::HELD_BACK, OrderEmail::query()->where('order_id', $third->id)->where('recipient', 'buyer')->value('outcome'));

        $this->assertContains('The buyer was not emailed the order confirmation: the day’s limit for emails about orders had been reached.', $this->history($third));

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'limit for order emails') && ! str_contains(json_encode($context) ?: '', 'zq.marker'))->atLeast()->once();
        $entries = ActivityLogEntry::query()->where('action', ActivityAction::EmailsHeldBack)->get();
        $this->assertCount(1, $entries, 'said once a day in the activity log');

        // Marking as sent says so on the spot.
        $sent = app(Sending::class)->markSent($third, $third->items->modelKeys(), null, null, true, $this->administrator());
        $this->assertSame(OrderEmails::HELD_BACK, $sent['email'] ?? null);
        $this->assertNull($sent['shipment']->refresh()->buyer_told_at);

        // A new day.
        $this->travel(25)->hours();
        $fourth = $this->paidOrder(withPrint: false);
        $this->assertSame(OrderEmails::SENT, OrderEmail::query()->where('order_id', $fourth->id)->where('recipient', 'buyer')->value('outcome'));
    }

    public function test_these_emails_are_not_counted_against_the_ceiling_for_strangers_mail(): void
    {
        $before = Allowance::count('mail:outsiders');

        $this->paidOrder(withPrint: false);

        $this->assertSame($before, Allowance::count('mail:outsiders'));
        $this->assertSame(2, OrderEmails::countedToday());
    }

    public function test_on_a_test_site_an_email_to_a_buyer_is_withheld_and_the_history_says_so(): void
    {
        config(['site.mail.only_to' => self::STUDIO]);

        $order = $this->paidOrder(withPrint: false);

        $this->assertSame([self::STUDIO], array_column($this->mails(), 'to'), 'only the listed address was written to');
        $this->assertSame(OrderEmails::WITHHELD, OrderEmail::query()->where('order_id', $order->id)->where('recipient', 'buyer')->value('outcome'));
        $this->assertContains(
            'An email to the buyer was withheld: this test site only writes to listed addresses. It was the order confirmation.',
            $this->history($order),
        );

        $response = $this->actingAs($this->administrator())->post('/studio/orders/'.$order->id.'/sent', ['items' => $order->items->modelKeys(), 'tell_buyer' => true]);
        $response->assertRedirect();
        $answer = $this->get('/studio/orders/'.$order->id)->viewData('page')['flash']['orderAnswer'];
        $this->assertSame('warning', $answer['type']);
        $this->assertStringStartsWith('Marked as sent. This is a test site that only sends email to listed addresses', $answer['message']);
        $this->assertNull(Shipment::query()->sole()->buyer_told_at, 'she was not told');
        $this->assertCount(1, $this->mails());
    }

    public function test_without_a_contact_address_the_studio_email_is_noted_as_not_sent(): void
    {
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => null]);

        $order = $this->paidOrder(withPrint: false);

        $this->assertSame(['zq.marker@example.com'], array_column($this->mails(), 'to'));
        $this->assertSame([], $this->mails()[0]['replyTo']);
        $this->assertContains('The studio was not emailed the news of the new order: the site has no contact email address. You can set one in Site settings.', $this->history($order));
    }

    public function test_a_buyer_whose_details_were_removed_is_not_written_to(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $this->assertTrue(app(RemoveBuyerDetails::class)->from($order));
        $this->forget();

        $sent = app(Sending::class)->markSent($order->refresh(), $order->items->modelKeys(), null, null, true, $this->administrator());

        $this->assertSame(OrderEmails::NO_ADDRESS, $sent['email'] ?? null);
        $this->assertSame([], $this->mails());
    }

    public function test_the_part_and_rest_wording_of_the_sent_email(): void
    {
        $order = $this->paidOrder();
        [$original, $print] = $order->items->all();
        $sending = app(Sending::class);
        $by = $this->administrator();

        $first = $sending->markSent($order, [$original->id], null, null, false, $by);
        $this->assertNotNull($first);
        $part = (new OrderSent($first['shipment']->refresh()))->toMail($order);
        $this->assertSame('Part of your order '.$order->number.' has been sent', $part->subject);
        $this->assertStringContainsString('The rest will follow', implode(' ', array_map(strval(...), $part->introLines)));

        $second = $sending->markSent($order->refresh(), [$print->id], null, null, false, $by);
        $this->assertNotNull($second);
        $rest = (new OrderSent($second['shipment']->refresh()))->toMail($order);
        $this->assertSame('The rest of your order '.$order->number.' has been sent', $rest->subject);
        $this->assertStringNotContainsString('Tracking number', implode(' ', array_map(strval(...), $rest->introLines)));
    }
}
