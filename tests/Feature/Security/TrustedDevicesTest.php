<?php

namespace Tests\Feature\Security;

use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Security\DeviceLabel;
use App\Security\TrustedDevices;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Trusted devices (plan section 9, "Trusted devices"; D-007, D-065): the
 * regression tests the plan lists, and what a hostile reviewer would try.
 * App\Security\TrustedDevices and App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable
 * are what is under test. Revocation by each rule is in RevocationTest.
 */
class TrustedDevicesTest extends TestCase
{
    use RefreshDatabase, TwoFactorCodes;

    // Trusting a device.

    public function test_after_a_correct_code_she_can_trust_the_device_and_only_the_hash_is_stored(): void
    {
        $user = User::factory()->editor()->create();

        $response = $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')
            ->signInWithCode($user, challenge: ['trust_device' => '1']);

        $response->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);

        $token = $this->trustedCookieValue($response);
        $device = TrustedDevice::query()->sole();

        $this->assertSame($user->id, $device->user_id);
        $this->assertSame(hash('sha256', $token), $device->token_hash);
        $this->assertSame('Chrome on Windows', $device->label);
        $this->assertSame('127.0.0.1', $device->ip_address);
        $this->assertNull($device->last_used_at);
        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), $device->expires_at->getTimestamp(), 5);

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::DeviceTrusted)->sole();
        $this->assertSame($user->id, $entry->user_id);
        $this->assertStringContainsString('Chrome on Windows', $entry->summary);
    }

    public function test_the_cookie_is_random_256_bits_http_only_secure_strict_host_only_and_named_for_this_environment(): void
    {
        $user = User::factory()->editor()->create();

        $response = $this->signInWithCode($user, challenge: ['trust_device' => '1']);

        $cookie = $response->getCookie(TrustedDevices::cookieName());
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain(), 'host-only: no Domain attribute');
        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), $cookie->getExpiresTime(), 120);

        // The browser enforces Secure, Path=/ and no Domain for this prefix.
        $this->assertStringStartsWith('__Host-', TrustedDevices::cookieName());
        // Follows the session cookie's name, which differs per environment.
        config(['session.cookie' => 'cornelia_e2e_session']);
        $this->assertSame('__Host-cornelia_e2e_trusted_device', TrustedDevices::cookieName());
        config(['session.cookie' => 'cornelia-hull-session']);
        $this->assertSame('__Host-cornelia_hull_trusted_device', TrustedDevices::cookieName());

        // 32 random bytes, base64url: 43 characters, and never the same twice.
        $token = (string) $cookie->getValue();
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $token);
        $this->assertSame(32, strlen((string) base64_decode(strtr($token, '-_', '+/'), true)));
        $this->assertNotSame(TrustedDevices::newToken(), TrustedDevices::newToken());

        // Stored in the browser encrypted, like every cookie of the site.
        $raw = $response->getCookie(TrustedDevices::cookieName(), decrypt: false);
        $this->assertNotSame($token, $raw?->getValue());
    }

    public function test_nothing_is_trusted_without_ticking_the_box(): void
    {
        $user = User::factory()->editor()->create();

        $response = $this->signInWithCode($user);

        $this->assertAuthenticatedAs($user);
        $this->assertNull($response->getCookie(TrustedDevices::cookieName()));
        $this->assertSame(0, TrustedDevice::query()->count());
    }

    public function test_a_recovery_code_signs_in_once_but_never_trusts_the_device(): void
    {
        $user = User::factory()->editor()->create();
        $code = $this->recoveryCodesOf($user)[0];

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $response = $this->post(route('two-factor.login.store'), ['recovery_code' => $code, 'trust_device' => '1']);

        $response->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);
        $this->assertNull($response->getCookie(TrustedDevices::cookieName()));
        $this->assertSame(0, TrustedDevice::query()->count());
        $this->assertNotContains($code, $this->recoveryCodesOf($user), 'A recovery code works once.');
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::RecoveryCodeUsed)->count());

        // Used once, it does not work again.
        Auth::logout();
        $this->flushSession();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->post(route('two-factor.login.store'), ['recovery_code' => $code])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    // Using a trusted device.

    public function test_the_password_on_a_trusted_device_skips_the_code(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);

        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('studio.home'))
            ->assertSessionMissing('login.id');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(TrustedDevice::query()->sole()->last_used_at);
    }

    public function test_use_notes_the_time_but_never_extends_the_ninety_days(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);
        $expires = TrustedDevice::query()->sole()->expires_at;

        $this->travel(60)->days();

        $response = $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
        $device = TrustedDevice::query()->sole();
        $this->assertSame($expires->getTimestamp(), $device->expires_at->getTimestamp());
        $this->assertSame(now()->getTimestamp(), $device->last_used_at?->getTimestamp());
        $this->assertNull($response->getCookie(TrustedDevices::cookieName()), 'The cookie is not given out again.');

        // Day 91: asked for the code again.
        Auth::logout();
        $this->flushSession();
        $this->travel(31)->days();
        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
    }

    // Anything else asks for the code as usual, and says nothing about why.

    public function test_another_persons_token_does_not_skip_the_code(): void
    {
        $alice = User::factory()->editor()->create();
        $bob = User::factory()->editor()->create();
        $bobsToken = $this->trustedTokenFor($bob);

        $this->assertAskedForCode($alice, $bobsToken);
        $this->assertNull(TrustedDevice::query()->sole()->last_used_at, "Bob's device was not used.");
    }

    public function test_an_expired_token_does_not_skip_the_code(): void
    {
        $user = User::factory()->editor()->create();
        $token = TrustedDevices::newToken();
        TrustedDevice::factory()->for($user)->withToken($token)->expired()->create();

        $this->assertAskedForCode($user, $token);
    }

    /**
     * The plan asks that a token be "compared in constant time". There is one
     * comparison, the database's equality on the token's SHA-256 hash
     * (App\Security\TrustedDevices explains why that is enough; timing itself
     * cannot be tested here). These pin each condition of that lookup on its
     * own: the hash (this test), the person (another person's token, above)
     * and the expiry (an expired token, above).
     */
    public function test_her_own_unexpired_row_with_a_hash_one_character_off_does_not_match(): void
    {
        $user = User::factory()->editor()->create();
        $token = TrustedDevices::newToken();
        $hash = TrustedDevices::hash($token);
        $offByOne = substr($hash, 0, -1).($hash[63] === '0' ? '1' : '0');
        TrustedDevice::factory()->for($user)->create(['token_hash' => $offByOne]);

        $this->assertAskedForCode($user, $token);
        $this->assertNull(TrustedDevice::query()->sole()->last_used_at);

        // Control: the same row with the exact hash does match.
        TrustedDevice::query()->sole()->update(['token_hash' => $hash]);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        RateLimiter::clear(md5('login'.implode('|', [$user->email, '127.0.0.1'])));
        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('studio.home'));
    }

    public function test_a_revoked_token_does_not_skip_the_code(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('trusted-devices.destroy', TrustedDevice::query()->sole()))
            ->assertRedirect(route('trusted-devices.index'));
        Auth::logout();
        $this->flushSession();

        $this->assertSame(0, TrustedDevice::query()->count());
        $this->assertAskedForCode($user, $token);
    }

    public function test_tampered_truncated_oversized_and_empty_cookies_ask_for_the_code(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);

        $values = [
            'one character changed' => substr($token, 0, -1).($token[-1] === 'A' ? 'B' : 'A'),
            'truncated' => substr($token, 0, 42),
            'one too long' => $token.'A',
            'oversized' => str_repeat($token, 100),
            'empty' => '',
            'the stored hash itself' => TrustedDevice::query()->sole()->token_hash,
            'padded' => $token.'=',
            'with a newline' => $token."\n",
            'not base64url' => str_repeat('*', 43),
        ];

        foreach ($values as $label => $value) {
            $this->assertAskedForCode($user, $value, $label);
        }

        // Not encrypted by the site: refused before it is even read.
        $this->withUnencryptedCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        $this->assertGuest();

        $this->assertNull(TrustedDevice::query()->sole()->last_used_at);
    }

    public function test_a_wrong_password_with_a_valid_token_fails_like_any_wrong_password(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);

        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'not-the-password'])
            ->assertSessionHasErrors(['email' => __('auth.failed')])
            ->assertSessionMissing('login.id');

        $this->assertGuest();
        $this->assertNull(TrustedDevice::query()->sole()->last_used_at);
    }

    public function test_a_token_for_a_disabled_person_does_nothing(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);
        $request = Request::create('/login', 'POST', cookies: [TrustedDevices::cookieName() => $token]);
        $this->assertNotNull(app(TrustedDevices::class)->current($request, $user), 'The control: it works while enabled.');

        $user->forceFill(['disabled_at' => now()])->save();
        $this->assertNull(app(TrustedDevices::class)->current($request, $user), 'Refused by the lookup itself, not only by sign-in.');

        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => __('auth.failed')])
            ->assertSessionMissing('login.id');

        $this->assertGuest();
        $this->assertNull(TrustedDevice::query()->sole()->last_used_at);
    }

    // A trusted-device token never signs anyone in.

    public function test_a_token_alone_signs_nobody_in_on_any_route(): void
    {
        $user = User::factory()->owner()->create();
        $token = $this->trustedTokenFor($user);
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->app['auth']->forgetGuards();
                $this->flushSession();

                $response = $this->call($method, $this->urlWithParameters($route), [], $this->cookiesForCall($token));

                $this->assertFalse($this->isAuthenticated(), "{$method} /{$route->uri()} signed someone in with only a trusted-device cookie.");
                $this->assertNotSame(500, $response->getStatusCode(), "{$method} /{$route->uri()} failed.");
                $checked++;
            }
        }

        $this->assertGreaterThan(50, $checked);
        $this->assertNull(TrustedDevice::query()->sole()->last_used_at, 'The token was never even used.');

        // The control: the same cookie, sent the same way, does skip the
        // code once the password is given, so the walk above really sent it.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->call('POST', route('login.store'), ['email' => $user->email, 'password' => 'password'], $this->cookiesForCall($token))
            ->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_challenge_cannot_be_skipped_with_a_token_or_a_stale_waiting_session(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);

        // Password typed, code not yet: the session holds the person waiting.
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));

        // The challenge without a code, with the trusted cookie: refused.
        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('two-factor.login.store'), [])
            ->assertRedirect(route('two-factor.login'));
        $this->assertGuest();

        // Nor does the waiting session open the studio, with or without it.
        $this->withCookie(TrustedDevices::cookieName(), $token)->get(route('studio.home'))->assertRedirect(route('login'));
        $this->assertGuest();

        // A wrong code: still refused, still waiting.
        $this->post(route('two-factor.login.store'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_stale_waiting_session_is_forgotten_by_the_next_sign_in(): void
    {
        $alice = User::factory()->editor()->create();
        $bob = User::factory()->editor()->create();
        $bobsToken = $this->trustedTokenFor($bob);

        // Alice typed her password and walked away from the code.
        $this->post(route('login.store'), ['email' => $alice->email, 'password' => 'password'])
            ->assertSessionHas('login.id', $alice->id);

        // Bob signs in on the same browser, trusted: Alice's wait is gone.
        $this->withCookie(TrustedDevices::cookieName(), $bobsToken)
            ->post(route('login.store'), ['email' => $bob->email, 'password' => 'password'])
            ->assertSessionMissing('login.id');
        $this->assertAuthenticatedAs($bob);
    }

    public function test_a_person_disabled_while_waiting_for_the_code_is_refused_at_the_code(): void
    {
        $user = User::factory()->editor()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));

        $user->forceFill(['disabled_at' => now()])->save();

        $response = $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user), 'trust_device' => '1']);

        $response->assertRedirect(route('login'))->assertSessionMissing('login.id');
        $this->assertGuest();
        $this->assertSame(0, TrustedDevice::query()->count());
    }

    // Rate limits still apply with a trusted cookie.

    public function test_the_sign_in_limit_applies_with_a_trusted_cookie(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);

        RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertTooManyRequests();

        $this->assertGuest();
        $this->assertNull(TrustedDevice::query()->sole()->last_used_at);
    }

    public function test_the_challenge_limit_applies_with_a_trusted_cookie(): void
    {
        $user = User::factory()->editor()->create();
        $token = $this->trustedTokenFor($user);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));

        for ($i = 0; $i < 5; $i++) {
            $this->withCookie(TrustedDevices::cookieName(), $token)
                ->post(route('two-factor.login.store'), ['code' => '000000'])
                ->assertRedirect(route('two-factor.login'));
        }

        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])
            ->assertTooManyRequests();

        $this->assertGuest();
    }

    // The raw token is never stored, logged or compared by the database.

    public function test_the_raw_token_never_reaches_the_database_the_logs_or_the_activity_log(): void
    {
        $queries = [];
        $logged = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql.' '.json_encode($query->bindings);
        });
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        Log::info('the log listener works');

        $user = User::factory()->editor()->create();
        $response = $this->signInWithCode($user, challenge: ['trust_device' => '1']);
        $token = $this->trustedCookieValue($response);

        Auth::logout();
        $this->flushSession();
        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($user);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->withCookie(TrustedDevices::cookieName(), $token)
            ->get(route('trusted-devices.index'))
            ->assertOk();

        // No query ever carried it: lookups are by its hash.
        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $this->assertStringNotContainsString($token, $query);
        }
        $this->assertTrue(collect($queries)->contains(fn (string $q) => str_contains($q, hash('sha256', $token))));

        // Not in any row of any table, the activity log included. Only
        // this database's tables: the listing otherwise names those of
        // every database the account can see, and the development database
        // may hold a table this one does not.
        foreach (Schema::getTableListing(DB::connection()->getDatabaseName(), schemaQualified: false) as $table) {
            $this->assertStringNotContainsString($token, DB::table($table)->get()->toJson(), "The token is in {$table}.");
        }

        // Not in anything logged, nor in the session.
        $this->assertContains('the log listener works []', $logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($token, $line);
        }
        $this->assertStringNotContainsString($token, (string) json_encode(session()->all()));

        // Nor in what the page sends to the browser.
        $page = $this->withSession(['auth.password_confirmed_at' => time()])
            ->withCookie(TrustedDevices::cookieName(), $token)
            ->get(route('trusted-devices.index'));
        $this->assertStringNotContainsString($token, (string) $page->getContent());
        $this->assertStringNotContainsString(hash('sha256', $token), (string) $page->getContent());
    }

    // The list under My account.

    public function test_the_list_shows_her_unexpired_devices_with_this_one_marked(): void
    {
        $user = User::factory()->editor()->create();
        $other = User::factory()->editor()->create();
        $token = TrustedDevices::newToken();
        TrustedDevice::factory()->for($user)->withToken($token)->create(['label' => 'Chrome on Windows', 'last_used_at' => now()->subDay()]);
        TrustedDevice::factory()->for($user)->create(['label' => 'Safari on iPhone', 'created_at' => now()->subDays(3)]);
        TrustedDevice::factory()->for($user)->expired()->create(['label' => 'Expired one']);
        TrustedDevice::factory()->for($other)->create(['label' => 'Someone else’s']);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->withCookie(TrustedDevices::cookieName(), $token)
            ->get(route('trusted-devices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/account/trusted-devices')
                ->where('days', 90)
                ->has('devices', 2)
                ->where('devices.0.label', 'Chrome on Windows')
                ->where('devices.0.isCurrent', true)
                ->whereNot('devices.0.lastUsedAt', null)
                ->has('devices.0.trustedAt')
                ->has('devices.0.expiresAt')
                ->missing('devices.0.token_hash')
                ->where('devices.1.label', 'Safari on iPhone')
                ->where('devices.1.isCurrent', false)
                ->where('devices.1.lastUsedAt', null),
            );
    }

    public function test_she_can_revoke_one_device_and_this_browser_forgets_its_cookie(): void
    {
        $user = User::factory()->editor()->create();
        $token = TrustedDevices::newToken();
        $mine = TrustedDevice::factory()->for($user)->withToken($token)->create();
        $other = TrustedDevice::factory()->for($user)->create();

        $response = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->withCookie(TrustedDevices::cookieName(), $token)
            ->delete(route('trusted-devices.destroy', $mine));

        $response->assertRedirect(route('trusted-devices.index'));
        $this->assertModelMissing($mine);
        $this->assertModelExists($other);
        $this->assertTrue($response->getCookie(TrustedDevices::cookieName(), decrypt: false)?->isCleared());

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::DeviceRevoked)->sole();
        $this->assertStringContainsString('no longer trusted, from My account', $entry->summary);
    }

    public function test_she_can_revoke_all_her_devices_and_no_one_elses(): void
    {
        $user = User::factory()->editor()->create();
        $other = User::factory()->editor()->create();
        TrustedDevice::factory()->for($user)->count(3)->create();
        $theirs = TrustedDevice::factory()->for($other)->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('trusted-devices.destroy-all'))
            ->assertRedirect(route('trusted-devices.index'));

        $this->assertSame(0, $user->trustedDevices()->count());
        $this->assertModelExists($theirs);
        $this->assertStringContainsString('all 3 trusted devices', ActivityLogEntry::query()->where('action', ActivityAction::DeviceRevoked)->sole()->summary);
    }

    public function test_she_cannot_revoke_someone_elses_device(): void
    {
        $user = User::factory()->owner()->create();
        $theirs = TrustedDevice::factory()->for(User::factory()->editor())->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('trusted-devices.destroy', $theirs))
            ->assertNotFound();

        $this->assertModelExists($theirs);
    }

    // Expired rows are deleted (security review L-3).

    public function test_the_prune_deletes_only_expired_devices(): void
    {
        $user = User::factory()->editor()->create();
        $kept = TrustedDevice::factory()->for($user)->create();
        TrustedDevice::factory()->for($user)->expired()->create();
        TrustedDevice::factory()->for($user)->create(['expires_at' => now()]);

        $this->artisan('model:prune', ['--model' => [TrustedDevice::class]])->assertSuccessful();

        $this->assertSame([$kept->id], TrustedDevice::query()->pluck('id')->all());
    }

    public function test_the_prune_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'model:prune')
                && str_contains((string) $event->command, 'TrustedDevice'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->sole()->expression);
    }

    public function test_device_labels_are_plain_words(): void
    {
        $labels = [
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Safari/605.1.15' => 'Safari on Mac',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0' => 'Edge on Windows',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Mobile/15E148 Safari/604.1' => 'Safari on iPhone',
            'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0' => 'Firefox on Linux',
            'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36' => 'Chrome on Android',
            '' => 'An unknown browser',
        ];

        foreach ($labels as $userAgent => $label) {
            $this->assertSame($label, DeviceLabel::fromUserAgent($userAgent));
        }
    }

    private function trustedTokenFor(User $user): string
    {
        $token = TrustedDevices::newToken();
        TrustedDevice::factory()->for($user)->withToken($token)->create();

        return $token;
    }

    private function trustedCookieValue(TestResponse $response): string
    {
        $cookie = $response->getCookie(TrustedDevices::cookieName());
        $this->assertNotNull($cookie, 'No trusted-device cookie was set.');

        return (string) $cookie->getValue();
    }

    private function assertAskedForCode(User $user, string $cookieValue, string $label = 'a token'): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        // Each value is one attempt; the limit itself is tested below.
        RateLimiter::clear(md5('login'.implode('|', [$user->email, '127.0.0.1'])));

        $this->withCookie(TrustedDevices::cookieName(), $cookieValue)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'))
            ->assertSessionHas('login.id', $user->id);

        $this->assertFalse($this->isAuthenticated(), "{$label}: signed in without the code.");
    }

    /**
     * The route's address with every parameter filled with 1.
     */
    private function urlWithParameters(RoutingRoute $route): string
    {
        return '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');
    }

    /**
     * The cookie as the site encrypts it, for call(), which does not use the
     * cookies set with withCookie().
     *
     * @return array<string, string>
     */
    private function cookiesForCall(string $token): array
    {
        return [TrustedDevices::cookieName() => encrypt(
            CookieValuePrefix::create(TrustedDevices::cookieName(), app('encrypter')->getKey()).$token,
            false,
        )];
    }
}
