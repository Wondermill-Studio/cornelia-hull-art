<?php

namespace Tests\Feature\Mail;

use App\Enums\SettingKey;
use App\Support\MailReadiness;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The email readiness check (`site:check-mail`, App\Support\MailReadiness):
 * an example sender, a mailer that sends nothing, or a reply with nowhere
 * to go is said, and the command fails on it.
 */
class MailReadinessTest extends TestCase
{
    use RefreshDatabase;

    /** Settings a live site could have. */
    private function live(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => 'smtp.mailprovider.net',
            'mail.from.address' => 'studio@corneliahull.com',
            'mail.from.name' => 'Cornelia Hull',
            'mail.reply_to' => null,
        ]);
        app(SiteSettings::class)->setMany([
            SettingKey::ContactEmail->value => 'cornelia@corneliahull.com',
            SettingKey::ShopEnabled->value => true,
        ]);
    }

    /** @return list<string> */
    private function faults(): array
    {
        return app(MailReadiness::class)->faults();
    }

    public function test_settings_a_live_site_could_have_pass_and_the_command_says_so(): void
    {
        $this->live();

        $this->assertSame([], $this->faults());
        $this->artisan('site:check-mail')
            ->expectsOutputToContain('Nothing wrong was found.')
            ->assertSuccessful();
    }

    public function test_the_frameworks_example_sender_fails(): void
    {
        $this->live();
        config(['mail.from.address' => 'hello@example.com']);

        $this->assertSame(['MAIL_FROM_ADDRESS (hello@example.com) is an example or reserved address: set the address the site’s emails are really sent from, on the site’s own domain.'], $this->faults());
        $this->artisan('site:check-mail')
            ->expectsOutputToContain('MAIL_FROM_ADDRESS (hello@example.com) is an example or reserved address')
            ->assertFailed();
    }

    public function test_a_missing_sender_a_wrong_one_the_default_name_and_a_mailer_that_sends_nothing_each_fail(): void
    {
        $this->live();
        config(['mail.from.address' => '', 'mail.from.name' => 'Laravel', 'mail.default' => 'log']);

        $this->assertSame([
            'MAIL_FROM_ADDRESS is not set: the site’s emails would have no sender.',
            'MAIL_FROM_NAME is the framework’s default, “Laravel”: set the name the emails are from, such as the site’s name.',
            'MAIL_MAILER is “log”, which keeps emails instead of sending them.',
        ], $this->faults());

        config(['mail.from.address' => 'not an address', 'mail.from.name' => '', 'mail.default' => 'array']);
        $this->assertSame([
            'MAIL_FROM_ADDRESS (not an address) is not an email address.',
            'MAIL_FROM_NAME is empty: set the name the emails are from, such as the site’s name.',
            'MAIL_MAILER is “array”, which keeps emails instead of sending them.',
        ], $this->faults());
        $this->artisan('site:check-mail')->assertFailed();
    }

    public function test_a_mailer_judged_by_what_it_is_not_its_name(): void
    {
        $this->live();

        // Mistyped: no such mailer, so every email would fail.
        config(['mail.default' => 'smpt']);
        $this->assertSame(
            ['MAIL_MAILER is “smpt”, which config/mail.php does not define: no email could be sent.'],
            $this->faults(),
        );

        // A name that hides a transport that sends nothing.
        config(['mail.default' => 'quiet', 'mail.mailers.quiet' => ['transport' => 'log']]);
        $this->assertSame(
            ['MAIL_MAILER is “quiet”, which keeps emails instead of sending them.'],
            $this->faults(),
        );

        // SMTP to this machine or a development catcher, as copied from
        // the development settings.
        foreach (['127.0.0.1', 'localhost', 'mailpit', '::1', ''] as $host) {
            config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => $host]);
            $this->assertCount(1, $this->faults(), $host);
            $this->assertStringContainsString('is this machine or a development mail catcher', $this->faults()[0]);
        }

        config(['mail.mailers.smtp.host' => 'smtp.mailprovider.net', 'mail.mailers.smtp.url' => 'smtp://user:secret@mailpit:1025']);
        $this->assertStringContainsString('(MAIL_HOST or MAIL_URL, mailpit)', $this->faults()[0]);
        $this->assertStringNotContainsString('secret', $this->faults()[0]);

        // A failover is judged by the mailer it uses while that works; a
        // round robin by all of its mailers.
        config(['mail.mailers.smtp.url' => null, 'mail.default' => 'failover', 'mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['smtp', 'log']]]);
        $this->assertSame([], $this->faults());
        config(['mail.mailers.failover.mailers' => ['log', 'smtp']]);
        $this->assertSame(
            ['The mailer “failover” uses “log”, which keeps emails instead of sending them.'],
            $this->faults(),
        );
        config(['mail.default' => 'roundrobin', 'mail.mailers.roundrobin' => ['transport' => 'roundrobin', 'mailers' => ['smtp', 'array']]]);
        $this->assertSame(
            ['The mailer “roundrobin” uses “array”, which keeps emails instead of sending them.'],
            $this->faults(),
        );

        $this->artisan('site:check-mail')->assertFailed();
    }

    public function test_a_reply_with_nowhere_meant_to_receive_it_fails(): void
    {
        $this->live();

        // The shop on, and no contact email: buyers' emails have no Reply-To.
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => null]);
        $this->assertSame(['The shop or commission requests are on and Site settings has no contact email: nobody is emailed when an order is paid or a request arrives.'], $this->faults());

        // Nothing taken: no email is caused by a buyer, so nothing to say.
        app(SiteSettings::class)->setMany([SettingKey::ShopEnabled->value => false]);
        $this->assertSame([], $this->faults());

        // A contact email that is an example.
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => 'studio.contact@example.com']);
        $this->assertSame(['The contact email in Site settings (studio.contact@example.com) is an example or reserved address: the studio’s emails and buyers’ replies would go there.'], $this->faults());

        // A reply address set for every email.
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => 'cornelia@corneliahull.com']);
        config(['mail.reply_to' => ['address' => 'noreply@site.test', 'name' => null]]);
        $this->assertSame(['The reply address set for every email (mail.reply_to, noreply@site.test) is an example or reserved address: replies would go there.'], $this->faults());
    }

    public function test_the_command_reads_only_and_sends_nothing(): void
    {
        Mail::fake();
        $this->live();

        $this->artisan('site:check-mail')->assertSuccessful();
        Mail::assertNothingOutgoing();
    }

    public function test_reserved_and_example_domains_are_told_from_real_ones(): void
    {
        foreach (['a@example.com', 'a@mail.example.org', 'a@example.net', 'a@studio.example', 'a@e2e.localhost.test', 'a@site.invalid', 'a@localhost', 'a@EXAMPLE.COM', 'nobody'] as $placeholder) {
            $this->assertTrue(MailReadiness::isPlaceholder($placeholder), $placeholder);
        }

        foreach (['a@corneliahull.com', 'a@examples.com', 'a@mail.testing.org', 'a@example.com.au'] as $real) {
            $this->assertFalse(MailReadiness::isPlaceholder($real), $real);
        }
    }
}
