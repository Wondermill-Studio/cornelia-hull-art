<?php

namespace Tests\Feature\People;

use App\Actions\People\InvitePerson;
use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\InvitationToStudio;
use App\Security\LinkToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReadsStoredSessions;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Follow-up security review of F-1 (a planted session and the invitation
 * link) with session blocking and the "replaced session" marker in the
 * path, and of what opening /invitation/{anything} or /set-up/{anything}
 * does to a browser that did not choose to open it. Database sessions and
 * real cookies, one request at a time.
 */
class PeopleLinksTest extends TestCase
{
    use ReadsStoredSessions;
    use RefreshDatabase;
    use TwoFactorCodes;

    private const PASSWORD = 'a-new-long-password';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->storeSessionsInDatabase();
    }

    /**
     * The attacker holds the planted cookie throughout and polls /invitation
     * and the accept form before, during and after; the invitee opens the
     * link twice, a mail scanner opened it first in its own session.
     */
    public function test_the_planted_cookie_never_sees_or_accepts_the_invitation(): void
    {
        $owner = User::factory()->owner()->create();
        app(InvitePerson::class)($owner, 'Ada Lovelace', 'ada@example.com', UserRole::Administrator);
        $link = $this->linkSentTo('ada@example.com');

        $planted = $this->cookieFrom($this->send(null, 'get', route('login')));

        // Before she opens it.
        $this->send($planted, 'get', route('invitation.show'))->assertInertia(fn (Assert $p) => $p->component('auth/link-unusable'));

        // A mail scanner follows the link in a session of its own.
        $scanner = $this->cookieFrom($this->send(null, 'get', $link));
        $this->send($scanner, 'get', route('invitation.show'))->assertInertia(fn (Assert $p) => $p->component('auth/accept-invitation'));

        // She opens it with the planted cookie, twice.
        $hers = $this->cookieFrom($this->send($planted, 'get', $link)->assertStatus(303));
        $this->assertNotSame($planted, $hers);
        $hersAgain = $this->cookieFrom($this->send($hers, 'get', $link)->assertStatus(303));
        $this->assertNotSame($hers, $hersAgain);

        // During the first minute the planted cookie is answered "try again".
        $this->send($planted, 'get', route('invitation.show'))->assertStatus(503)->assertCookieMissing(config('session.cookie'));
        $this->send($planted, 'post', route('invitation.accept'), ['password' => 'attacker-password-1', 'password_confirmation' => 'attacker-password-1'])->assertStatus(503);
        // Her first replaced id too.
        $this->send($hers, 'get', route('invitation.show'))->assertStatus(503);

        // After it, a session that is simply empty.
        $this->travel(2)->minutes();
        $this->send($planted, 'get', route('invitation.show'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('auth/link-unusable'));
        $this->send($planted, 'post', route('invitation.accept'), ['password' => 'attacker-password-1', 'password_confirmation' => 'attacker-password-1'])->assertRedirect(route('invitation.show'));
        $this->assertDatabaseMissing('users', ['email' => 'ada@example.com']);

        // Her second visit still shows her the page, and she accepts.
        $this->send($hersAgain, 'get', route('invitation.show'))->assertInertia(fn (Assert $p) => $p->component('auth/accept-invitation')->where('invitedName', 'Ada Lovelace'));
        $this->send($hersAgain, 'post', route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertRedirect(route('studio.secure-account'));
        $this->assertSame(UserRole::Administrator, User::query()->where('email', 'ada@example.com')->sole()->studioRole());

        // The scanner's session cannot accept a used link.
        $this->send($scanner, 'post', route('invitation.accept'), ['password' => 'scanner-password-1', 'password_confirmation' => 'scanner-password-1'])->assertRedirect(route('invitation.show'));
        $this->assertSame(1, User::query()->where('email', 'ada@example.com')->count());
    }

    /**
     * A guest half way through signing in (password right, code not yet
     * typed) is sent by someone else to /invitation/<garbage>: her session
     * gets a new id but keeps the waiting sign-in, so it is no sign-out.
     */
    public function test_a_stranger_sending_a_waiting_guest_to_a_garbage_link_does_not_lose_her_sign_in(): void
    {
        $user = User::factory()->editor()->create();

        $waiting = $this->cookieFrom($this->send(null, 'post', route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login')));

        $moved = $this->cookieFrom($this->send($waiting, 'get', route('invitation.open', ['token' => 'garbage']))->assertStatus(303));
        $this->assertNotSame($waiting, $moved, 'Opening did not give a new id.');

        $this->send($moved, 'post', route('two-factor.login.store'), ['code' => $this->codeFor($user)])->assertRedirect(route('studio.home'));
        $this->assertSame($user->id, DB::table('sessions')->whereNotNull('user_id')->value('user_id'));
    }

    /**
     * Someone signed in sent to either kind of link: the session is left as
     * it is (same id, still signed in, nothing stored).
     */
    public function test_a_signed_in_person_sent_to_any_link_keeps_her_session(): void
    {
        $user = User::factory()->editor()->create();
        $waiting = $this->cookieFrom($this->send(null, 'post', route('login.store'), ['email' => $user->email, 'password' => 'password']));
        $signedIn = $this->cookieFrom($this->send($waiting, 'post', route('two-factor.login.store'), ['code' => $this->codeFor($user)]));

        foreach ([
            route('invitation.open', ['token' => 'garbage']),
            route('invitation.open', ['token' => LinkToken::generate()]),
            route('set-up.open', ['token' => 'garbage']),
            route('set-up.open', ['token' => LinkToken::generate()]),
        ] as $address) {
            $response = $this->send($signedIn, 'get', $address);
            $this->assertSame($signedIn, $this->cookieFrom($response), "The session id changed at {$address}.");
            $this->assertSame($user->id, DB::table('sessions')->where('id', $signedIn)->value('user_id'));
        }

        $this->assertStringNotContainsString('invitation_link', $this->storedSessions());
        $this->assertStringNotContainsString('set_up_link', $this->storedSessions());
    }

    // Helpers.

    private function send(?string $cookie, string $method, string $url, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();

        $request = $cookie === null ? $this : $this->withCookie(config('session.cookie'), $cookie);
        $response = $request->{$method}($url, $data);
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        return $response;
    }

    private function cookieFrom(TestResponse $response): string
    {
        $value = $response->getCookie(config('session.cookie'))?->getValue();
        $this->assertIsString($value, 'No session cookie in the answer.');

        return $value;
    }

    private function linkSentTo(string $email): string
    {
        $links = [];
        Notification::assertSentOnDemand(InvitationToStudio::class, function (InvitationToStudio $n, array $c, AnonymousNotifiable $to) use ($email, &$links): bool {
            if (in_array($email, (array) $to->routes['mail'], true)) {
                $links[] = $n->link;
            }

            return true;
        });

        return (string) end($links);
    }
}
