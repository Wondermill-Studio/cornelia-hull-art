<?php

namespace Tests\Feature\Mail;

use App\Enums\SettingKey;
use App\Models\User;
use App\Notifications\MailDress;
use App\Notifications\PasswordResetEmail;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Support\Shop\MakesOrders;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * How the site's emails are dressed (the design audit's AU-52): her name
 * at the head, the default theme's paper and button, her name and the
 * site's addresses at the foot, and none of Laravel's own boilerplate.
 * And where a buyer's reply goes, with a contact address and without.
 * The order's email is sent for real through the array mailer, so what is
 * read here is what would have left. Every buyer is made up.
 */
class MailDressTest extends TestCase
{
    use MakesOrders;
    use RefreshDatabase;
    use RunsTheShop;

    private const STUDIO = 'studio.contact@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop();
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => self::STUDIO]);
        config(['app.name' => 'Cornelia Example Art']);
    }

    public function test_the_emails_colours_are_the_default_themes_tokens(): void
    {
        $stylesheet = (string) file_get_contents(resource_path('css/themes/'.config('site.default_theme').'.css'));

        foreach (MailDress::TOKENS as $token => $colour) {
            $this->assertMatchesRegularExpression(
                '/^\s*'.preg_quote($token, '/').':\s*'.preg_quote($colour, '/').';/m',
                $stylesheet,
                $token.' of the default theme is no longer '.$colour.': change App\Notifications\MailDress with it.',
            );
        }

        // And the mail stylesheet writes no colour of its own.
        $theme = (string) file_get_contents(resource_path('views/vendor/mail/html/themes/studio.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|\brgba?\(|\bhsla?\(|\boklch\(/i', $theme);
        $this->assertSame('studio', config('mail.markdown.theme'));
    }

    public function test_an_order_confirmation_wears_her_name_the_sites_colours_and_no_boilerplate(): void
    {
        $this->paidOrder(withPrint: false);

        $mail = $this->sentTo('zq.marker@example.com');
        $html = (string) $mail->getHtmlBody();
        $text = html_entity_decode((string) $mail->getTextBody(), ENT_QUOTES | ENT_HTML5);

        $this->assertDressed($html);

        // The foot: her name, the site, and where to write.
        $this->assertStringContainsString('href="mailto:'.self::STUDIO.'"', $html);
        $this->assertStringContainsString('studio.contact@example.com', html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
        $this->assertStringContainsString("\nCornelia Example Art\nshop.example.test · ".self::STUDIO, $text);
        $this->assertNoBoilerplate($text);

        // The words are still all there, in both parts.
        $this->assertStringContainsString('Thank you for your order.', $text);
        $this->assertStringContainsString('Thank you for your order.', $html);

        // A reply goes to the studio.
        $this->assertSame([self::STUDIO], $this->replyTo($mail));
    }

    public function test_without_a_contact_address_an_email_is_still_sent_with_no_reply_address_at_all(): void
    {
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => null]);

        $this->paidOrder(withPrint: false);

        $mail = $this->sentTo('zq.marker@example.com');
        $html = (string) $mail->getHtmlBody();

        // No Reply-To header, rather than an empty one: a reply goes to
        // the address the site sends from.
        $this->assertSame([], $this->replyTo($mail));
        $this->assertFalse($mail->getHeaders()->has('Reply-To'));
        $this->assertSame((string) config('mail.from.address'), $mail->getFrom()[0]->getAddress());

        // The foot has her name and the site, and no empty place.
        $this->assertDressed($html);
        $this->assertStringNotContainsString('mailto:', $html);
        $this->assertStringNotContainsString(' · ', html_entity_decode((string) $mail->getTextBody(), ENT_QUOTES | ENT_HTML5));
    }

    public function test_a_studio_email_wears_the_same_dress(): void
    {
        $person = User::factory()->create();
        $mail = PasswordResetEmail::message($person, 'a-token');

        $html = (string) $mail->render();
        $text = html_entity_decode((string) app(Markdown::class)->renderText($mail->markdown, $mail->data()), ENT_QUOTES | ENT_HTML5);

        $this->assertDressed($html);
        $this->assertStringContainsString('Cornelia Example Art', $text);
        $this->assertNoBoilerplate($text);
    }

    private function assertDressed(string $html): void
    {
        // The head: her name, leading to the site.
        $this->assertMatchesRegularExpression(
            '#<td class="header"[^>]*>\s*<a href="https://shop\.example\.test"[^>]*>\s*Cornelia Example Art\s*</a>#',
            $html,
        );

        // The paper, the letter and the button, written into the elements.
        $this->assertStringContainsString('background-color: '.MailDress::PAPER, $html);
        $this->assertStringContainsString('background-color: '.MailDress::CARD, $html);
        $this->assertMatchesRegularExpression('/class="button button-primary"[^>]*background-color: '.MailDress::BUTTON.'/', $html);
        $this->assertMatchesRegularExpression('/class="button button-primary"[^>]*color: '.MailDress::BUTTON_INK.'/', $html);

        // The foot: her name and the site's address.
        $this->assertMatchesRegularExpression('#class="footer"[\s\S]*Cornelia Example Art[\s\S]*<a href="https://shop\.example\.test"#', $html);

        $this->assertNoBoilerplate($html);

        // Nothing fetched from anywhere: no picture, no stylesheet.
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<link', $html);
    }

    private function assertNoBoilerplate(string $part): void
    {
        $this->assertStringNotContainsString('All rights reserved', $part);
        $this->assertStringNotContainsString('©', $part);
        $this->assertStringNotContainsString('&copy;', $part);
        $this->assertStringNotContainsString('Laravel', $part);
    }

    private function sentTo(string $address): Email
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        foreach ($transport->messages() as $sent) {
            foreach ($sent->getEnvelope()->getRecipients() as $recipient) {
                if ($recipient->getAddress() === $address) {
                    $email = $sent->getOriginalMessage();
                    $this->assertInstanceOf(Email::class, $email);

                    return $email;
                }
            }
        }

        $this->fail('No email was sent to '.$address.'.');
    }

    /** @return list<string> */
    private function replyTo(Email $mail): array
    {
        return array_values(array_map(fn ($address): string => $address->getAddress(), $mail->getReplyTo()));
    }
}
