<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\StartSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReadsStoredSessions;
use Tests\TestCase;

/**
 * Two requests of one browser at once (App\Http\Middleware\StartSession,
 * config/session.php `block`).
 *
 * A session is read when a request starts and written whole when it ends,
 * so without turns a request that started before another one ended wrote
 * back what it had read, and wiped out the other's change: a refused form's
 * errors, a message, a sign-in step. The site settings screen then took a
 * refusal for a success. The browser suite reproduces that with real
 * requests (tests/Browser/session-turns.spec.ts); here the other request is
 * played by the test while this one waits (Sleep::whenFakingSleep), so the
 * order is exact.
 */
class SessionConcurrencyTest extends TestCase
{
    use ReadsStoredSessions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // JSON requests in tests send cookies only when asked to.
        $this->withCredentials();
    }

    private function sessionCookie(): string
    {
        return (string) config('session.cookie');
    }

    public function test_requests_of_one_session_take_turns(): void
    {
        Route::middleware('web')->get('/_test/session-value', fn () => response()->json([
            'seen' => session('written_by_the_other_request'),
        ]));

        $id = Str::random(40);
        $other = Cache::lock('session:'.$id);
        $this->assertTrue($other->get(), 'The other request holds the session.');

        // The other request finishes while this one waits: it writes the
        // session and lets go.
        Sleep::fake();
        $finished = false;
        Sleep::whenFakingSleep(function () use ($id, $other, &$finished): void {
            if (! $finished) {
                app('session')->driver()->getHandler()->write($id, (string) json_encode([
                    '_token' => Str::random(40),
                    'written_by_the_other_request' => true,
                ]));
                $other->release();
                $finished = true;
            }
        });

        $this->withCookie($this->sessionCookie(), $id)
            ->getJson('/_test/session-value')
            ->assertOk()
            ->assertJson(['seen' => true]);

        Sleep::assertSleptTimes(1);
    }

    public function test_without_turns_the_request_reads_the_session_before_the_other_has_written_it(): void
    {
        // What happened before: the request does not wait, and works on a
        // session the other request is about to overwrite.
        config(['session.block' => false]);
        Route::middleware('web')->get('/_test/session-value', fn () => response()->json([
            'seen' => session('written_by_the_other_request'),
        ]));

        $id = Str::random(40);
        $this->assertTrue(Cache::lock('session:'.$id)->get());
        Sleep::fake();

        $this->withCookie($this->sessionCookie(), $id)
            ->getJson('/_test/session-value')
            ->assertOk()
            ->assertJson(['seen' => null]);

        Sleep::assertNeverSlept();
    }

    public function test_a_request_that_cannot_have_its_turn_is_told_to_try_again_and_changes_nothing(): void
    {
        $this->storeSessionsInDatabase();
        Route::middleware('web')->post('/_test/session-write', function () {
            session(['written' => true]);

            return 'done';
        });

        $id = Str::random(40);
        $this->assertTrue(Cache::lock('session:'.$id)->get(), 'Another request holds the session for good.');
        Sleep::fake(syncWithCarbon: true);

        $this->withCookie($this->sessionCookie(), $id)
            ->postJson('/_test/session-write')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '1')
            ->assertJson(['message' => StartSession::TRY_AGAIN])
            ->assertCookieMissing($this->sessionCookie());

        $this->withCookie($this->sessionCookie(), $id)
            ->post('/_test/session-write')
            ->assertStatus(503)
            ->assertSee(StartSession::TRY_AGAIN)
            ->assertCookieMissing($this->sessionCookie());

        $this->assertSame(0, DB::table('sessions')->count(), 'Nothing was written.');
    }

    /**
     * Signs in as an administrator in a session of the test's own, stored
     * as in production, whose cookie every later request sends.
     */
    private function ownSession(): void
    {
        $this->storeSessionsInDatabase();
        $this->actingAs(User::factory()->administrator()->create());

        $id = $this->get('/studio/site-settings')->assertOk()->getCookie($this->sessionCookie())?->getValue();
        $this->assertIsString($id);
        $this->withCookie($this->sessionCookie(), $id);
    }

    private function refusedSave(): void
    {
        $this->from('/studio/site-settings')
            ->put('/studio/site-settings', ['theme' => 'morning-mist', 'contact_email' => 'not an address'])
            ->assertRedirect('/studio/site-settings')
            ->assertSessionHasErrors('contact_email');
    }

    public function test_a_background_request_leaves_a_refused_forms_errors_for_its_page(): void
    {
        $this->ownSession();
        $this->refusedSave();

        // The editor's session check, or another tab's autosave, lands
        // between the refusal and the page it redirects to.
        $this->getJson('/studio/session')->assertOk();

        $this->get('/studio/site-settings')
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/site-settings')
                ->has('errors.contact_email'));
    }

    public function test_a_page_load_still_uses_flashed_errors_up(): void
    {
        $this->ownSession();
        $this->refusedSave();

        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page->has('errors.contact_email'));
        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page->missing('errors.contact_email'));
    }

    public function test_a_request_that_waited_while_its_session_was_replaced_is_told_to_try_again(): void
    {
        $this->storeSessionsInDatabase();
        Route::middleware('web')->get('/_test/session-value', fn () => response()->json([
            'seen' => session('kept'),
        ]));
        // Signing in or out, or opening an emailed link: a new session, the
        // old one ended.
        Route::middleware('web')->post('/_test/replace-session', function () {
            session()->regenerate(true);
            session(['kept' => 'in the new session']);

            return 'replaced';
        });

        $old = $this->get('/_test/session-value')->assertOk()->getCookie($this->sessionCookie())?->getValue();
        $this->assertIsString($old);

        $new = $this->withCookie($this->sessionCookie(), $old)
            ->post('/_test/replace-session')
            ->assertOk()
            ->getCookie($this->sessionCookie())?->getValue();
        $this->assertIsString($new);
        $this->assertNotSame($old, $new);

        // A request sent with the old cookie before the browser had the new
        // one: run, it would send the old cookie back after the new one.
        $this->withCookie($this->sessionCookie(), $old)
            ->getJson('/_test/session-value')
            ->assertStatus(503)
            ->assertJson(['message' => StartSession::TRY_AGAIN])
            ->assertCookieMissing($this->sessionCookie());

        $this->assertSame(0, DB::table('sessions')->where('id', $old)->count(), 'The old session stays ended.');

        // Tried again, with the cookie the browser now has.
        $this->withCookie($this->sessionCookie(), $new)
            ->getJson('/_test/session-value')
            ->assertOk()
            ->assertJson(['seen' => 'in the new session']);
    }

    public function test_a_session_ended_from_elsewhere_goes_ahead_signed_out_as_before(): void
    {
        $this->storeSessionsInDatabase();
        Route::middleware('web')->get('/_test/session-value', fn () => response()->json([
            'seen' => session('kept'),
        ]));

        $id = $this->get('/_test/session-value')->getCookie($this->sessionCookie())?->getValue();
        $this->assertIsString($id);
        // Ended by another device (RevokeAccess) or expired: no request of
        // this browser replaced it.
        DB::table('sessions')->where('id', $id)->delete();

        $this->withCookie($this->sessionCookie(), $id)
            ->getJson('/_test/session-value')
            ->assertOk()
            ->assertCookie($this->sessionCookie());
    }
}
