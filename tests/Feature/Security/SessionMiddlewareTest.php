<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\StartSession;
use App\Models\User;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\Support\ReadsStoredSessions;
use Tests\TestCase;

/**
 * The session middleware that replaces Laravel's (App\Http\Middleware\StartSession):
 * it behaves as Laravel's does, except that an address holding a secret is
 * never kept in the stored session as "the previous address".
 *
 * The emailed links of work package 11 are covered in InvitationsTest and
 * SetUpLinksTest, the reset page in Auth\PasswordResetTest.
 */
class SessionMiddlewareTest extends TestCase
{
    use ReadsStoredSessions;
    use RefreshDatabase;

    public function test_it_is_the_one_the_web_group_uses_and_is_built_as_laravel_builds_its_own(): void
    {
        $this->assertContains(StartSession::class, app(Kernel::class)->getMiddlewareGroups()['web']);
        $this->assertNotContains(LaravelStartSession::class, app(Kernel::class)->getMiddlewareGroups()['web']);
        $this->assertSame(app(StartSession::class), app(StartSession::class));
    }

    public function test_session_blocking_still_works(): void
    {
        Route::middleware('web')->get('/_test/blocking', fn () => 'ok')->block(5, 5);

        $this->get('/_test/blocking')->assertOk()->assertSee('ok');
    }

    public function test_every_secret_address_is_listed(): void
    {
        foreach (StartSession::SECRET_ADDRESSES as $name) {
            $this->assertTrue(Route::has($name), "No route is named {$name}.");
        }

        $this->assertEqualsCanonicalizing(
            ['invitation.open', 'set-up.open', 'password.reset', 'verification.verify', 'email-change.confirm', 'order.show', 'order.check', 'order.pay', 'order.cancel', 'request.show', 'quote.show', 'quote.pay', 'quote.cancel'],
            StartSession::SECRET_ADDRESSES,
        );
    }

    public function test_an_email_verification_link_is_not_kept_in_the_stored_session(): void
    {
        $this->storeSessionsInDatabase();
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
        $signature = (string) parse_url($url, PHP_URL_QUERY);

        $this->actingAs($user)->get($url)->assertRedirect();

        $this->assertNotNull($user->fresh()?->email_verified_at);
        $this->assertStringNotContainsString($signature, $this->storedSessions());
    }

    public function test_an_email_change_link_is_not_kept_in_the_stored_session(): void
    {
        $this->storeSessionsInDatabase();
        $user = User::factory()->editor()->create();
        $url = URL::temporarySignedRoute('email-change.confirm', now()->addHour(), [
            'id' => $user->id,
            'hash' => hash('sha256', 'not-asked-for@example.com'),
        ]);
        $signature = (string) parse_url($url, PHP_URL_QUERY);

        $this->actingAs($user)->get($url)->assertRedirect(route('profile.edit'));

        $this->assertStringNotContainsString($signature, $this->storedSessions());
    }

    public function test_an_ordinary_address_is_still_kept_for_going_back(): void
    {
        $this->storeSessionsInDatabase();

        $this->get(route('login'))->assertOk();

        $this->assertStringContainsString('"_previous":{"url":"http:\\/\\/', $this->storedSessions());
        $this->assertStringContainsString('"route":"login"', $this->storedSessions());
    }
}
