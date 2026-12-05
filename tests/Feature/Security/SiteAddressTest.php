<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Notifications\InvitationToStudio;
use App\Notifications\TwoFactorWasReset;
use App\Support\SiteAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Emailed links start with APP_URL, never with the Host header of the
 * request that caused them (App\Support\SiteAddress).
 */
class SiteAddressTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://corneliahull.example';

    protected function tearDown(): void
    {
        URL::forceRootUrl(null);
        URL::forceScheme(null);

        parent::tearDown();
    }

    public function test_pinned_for_web_requests_everywhere_but_the_dev_stack_and_phpunit(): void
    {
        foreach (['production', 'e2e', 'staging'] as $environment) {
            $this->assertTrue(SiteAddress::pin($environment, self::SITE), $environment);
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }

        foreach (['local', 'testing'] as $environment) {
            $this->assertFalse(SiteAddress::pin($environment, self::SITE), $environment);
        }

        // Not on the command line: addresses there come from APP_URL anyway,
        // and generated code (Wayfinder) must keep relative addresses.
        $this->assertFalse(SiteAddress::pin('production', self::SITE, console: true));

        foreach ([null, '', 'not a url', 'javascript:alert(1)'] as $broken) {
            $this->assertFalse(SiteAddress::pin('production', $broken));
        }
    }

    public function test_an_invitation_sent_from_a_request_with_another_host_links_to_the_site(): void
    {
        Notification::fake();
        SiteAddress::pin('production', self::SITE);
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post('http://evil.example/studio/people/invitations', ['name' => 'Ada', 'email' => 'ada@example.com', 'role' => 'editor'])
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(InvitationToStudio::class, function (InvitationToStudio $notification, array $channels, AnonymousNotifiable $notifiable): bool {
            $this->assertStringStartsWith(self::SITE.'/invitation/', $notification->link);

            return true;
        });
    }

    public function test_a_set_up_link_sent_from_a_request_with_another_host_links_to_the_site(): void
    {
        Notification::fake();
        SiteAddress::pin('production', self::SITE);
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post('http://evil.example/studio/people/'.$editor->id.'/reset-two-factor')
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($editor, TwoFactorWasReset::class, function (TwoFactorWasReset $notification): bool {
            $this->assertStringStartsWith(self::SITE.'/set-up/', $notification->link);

            return true;
        });
    }

    public function test_without_it_the_request_host_would_be_used(): void
    {
        // The danger the pin removes, shown with the pin off (as in PHPUnit
        // and the dev stack).
        Notification::fake();
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post('http://evil.example/studio/people/invitations', ['name' => 'Ada', 'email' => 'ada@example.com', 'role' => 'editor'])
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(InvitationToStudio::class, function (InvitationToStudio $notification): bool {
            $this->assertStringStartsWith('http://evil.example/invitation/', $notification->link);

            return true;
        });
    }
}
