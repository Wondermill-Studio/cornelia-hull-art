<?php

namespace Tests\Feature\Mail;

use App\Enums\SettingKey;
use App\Models\Page;
use App\Models\Shipment;
use App\Notifications\Shop\OrderCancelled;
use App\Notifications\Shop\OrderConfirmed;
use App\Notifications\Shop\OrderRefunded;
use App\Notifications\Shop\OrderSent;
use App\Notifications\Shop\Requests\QuoteInvitation;
use App\Notifications\Shop\Requests\QuoteWithdrawn;
use App\Shop\Orders\Sending;
use App\Support\SiteSettings;
use Database\Seeders\PageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tests\Support\Shop\MakesOrders;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The emails to buyers and to people who asked for a piece ask for a reply
 * only where a reply reaches someone meant to read it
 * (App\Notifications\Shop\WritingBack): by reply when the site has a
 * contact email (the Reply-To); else through the Contact page when it is
 * on the site; else not at all.
 */
class WritingBackTest extends TestCase
{
    use MakesOrders;
    use MakesRequests;
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        // The Contact page, off the site as it starts.
        $this->seed(PageSeeder::class);
    }

    /**
     * The six emails that say how to answer, each as its words.
     *
     * @return array<string, string>
     */
    private function emails(): array
    {
        $order = $this->paidOrder(withPrint: false);
        app(Sending::class)->markSent($order, $order->items->modelKeys(), null, null, false, $this->administrator());
        $quote = $this->sentQuote();

        $notifications = [
            'confirmed' => new OrderConfirmed($order),
            'sent' => new OrderSent(Shipment::query()->sole()),
            'cancelled' => new OrderCancelled($order),
            'refunded' => new OrderRefunded($order),
            'quote' => new QuoteInvitation($quote, 'a-token'),
            'withdrawn' => new QuoteWithdrawn($quote),
        ];

        return array_map(fn (Notification $notification): string => self::words($notification), $notifications);
    }

    private static function words(Notification $notification): string
    {
        /** @var MailMessage $mail */
        $mail = $notification->toMail(new AnonymousNotifiable);

        // As a mail program shows them: the lines escape what they quote.
        return html_entity_decode(implode("\n", array_map(strval(...), [...$mail->introLines, ...$mail->outroLines])), ENT_QUOTES | ENT_HTML5);
    }

    private function contactPage(bool $on): void
    {
        $contact = Page::query()->where('slug', 'contact')->firstOrFail();

        if (! $on) {
            $contact->unpublish();

            return;
        }

        $contact->forceFill(['body' => '<p>Write to me.</p>'])->save();
        $contact->publish();
    }

    public function test_with_a_contact_email_each_asks_for_a_reply(): void
    {
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => 'studio.contact@example.com']);

        foreach ($this->emails() as $kind => $words) {
            $this->assertStringContainsString('reply to this email', $words, $kind);
            $this->assertStringNotContainsString('/contact', $words, $kind);
        }
    }

    public function test_without_one_each_points_to_the_contact_page_while_it_is_on_the_site(): void
    {
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => null]);
        $this->contactPage(true);
        $page = route('contact');

        foreach ($this->emails() as $kind => $words) {
            $this->assertStringNotContainsString('reply', $words, $kind);
            $this->assertStringContainsString('write to Cornelia', $words, $kind);
            $this->assertStringContainsString($page, $words, $kind);
        }
    }

    public function test_with_neither_none_asks_for_an_answer_it_cannot_receive(): void
    {
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => null]);
        $this->contactPage(false);

        $emails = $this->emails();

        foreach ($emails as $kind => $words) {
            $this->assertStringNotContainsString('reply', $words, $kind);
            $this->assertStringNotContainsString('/contact', $words, $kind);
        }

        // What is true is still said; someone who asked for a piece has
        // Cornelia's own address from writing to her.
        $this->assertStringContainsString('If you would still like what you chose, you are welcome to order it again on the website.', $emails['cancelled']);
        $this->assertStringContainsString('If you would like something changed, do not pay: write to Cornelia instead.', $emails['quote']);
        $this->assertStringContainsString('If she is preparing a new quote for you, it will arrive in an email of its own.', $emails['withdrawn']);
        $this->assertStringNotContainsString('If anything is not right', $emails['confirmed']);
    }
}
