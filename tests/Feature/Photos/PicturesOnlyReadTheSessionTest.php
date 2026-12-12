<?php

namespace Tests\Feature\Photos;

use App\Http\Controllers\Studio\PhotoController;
use App\Http\Middleware\StartSession;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\Support\ReadsStoredSessions;
use Tests\TestCase;

/**
 * A private picture only reads the session (App\Http\Middleware\StartSession,
 * change 5; D-288): no turn, no write, no cookie, and still refused to anyone
 * the session and the database do not show as permitted at that moment.
 *
 * Sessions here are stored in the database and found from their cookie, as
 * in production; actingAs() would skip reading the session altogether. The
 * cache is the database store, so the session's turn would show as queries
 * on cache_locks.
 */
class PicturesOnlyReadTheSessionTest extends TestCase
{
    use ReadsStoredSessions;
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    private Artwork $piece;

    private Photograph $photo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        config(['cache.default' => 'database']);
        $this->storeSessionsInDatabase();
        $this->withCredentials();
        $this->editor = User::factory()->editor()->create();
        $this->piece = Artwork::factory()->create();
        $this->photo = $this->upload($this->editor, $this->piece);
        // The upload's own headers (JSON, its ticket) are not this test's.
        $this->flushHeaders();
    }

    /**
     * As a new request in production would: a session store and a guard of
     * its own. (In a test every request shares one store, and what it read
     * before stays in memory, so an ended session would seem to live on.)
     */
    private function freshRequest(): void
    {
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
    }

    private function cookieName(): string
    {
        return (string) config('session.cookie');
    }

    /** A session in which this person signed in, stored as a real one is. */
    private function signedIn(User $user): string
    {
        $session = app('session')->driver();
        $session->setId($id = Str::random(40));
        $session->start();
        $session->put(Auth::guard('web')->getName(), $user->getAuthIdentifier());
        $session->save();
        $this->freshRequest();

        return $id;
    }

    private function picture(): string
    {
        return "/studio/artwork/{$this->piece->id}/photos/{$this->photo->id}/sizes/thumbnail?v=1";
    }

    private function source(): string
    {
        return "/studio/artwork/{$this->piece->id}/photos/{$this->photo->id}/source";
    }

    /**
     * @param  list<string>  $queries  the statements this request ran
     * @return TestResponse<Response>
     */
    private function fetch(string $url, ?string $sessionId, array &$queries = [], bool $json = false): TestResponse
    {
        $this->freshRequest();
        $log = [];
        DB::listen(function (QueryExecuted $query) use (&$log): void {
            $log[] = $query->sql;
        });

        $request = $sessionId === null ? $this : $this->withCookie($this->cookieName(), $sessionId);
        $response = $json ? $request->getJson($url) : $request->get($url);
        $queries = $log;
        $this->assertSame([], $response->headers->getCookies(), 'A picture sends no cookie: '.implode(', ', array_map(fn ($c) => $c->getName(), $response->headers->getCookies())));

        return $response;
    }

    private function storedSession(string $id): ?object
    {
        return DB::table('sessions')->where('id', $id)->first();
    }

    public function test_a_picture_reads_the_session_without_its_turn_writes_nothing_and_sends_no_cookie(): void
    {
        $id = $this->signedIn($this->editor);
        $before = $this->storedSession($id);

        // A page of the same browser is still at work and holds the turn.
        $this->assertTrue(Cache::lock('session:'.$id)->get());
        Sleep::fake();

        $queries = [];
        $response = $this->fetch($this->picture(), $id, $queries);

        $response->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertSame($this->derivativesDisk()->get("{$this->photo->id}/thumbnail.webp"), $response->streamedContent());
        Sleep::assertNeverSlept();
        $this->assertEquals($before, $this->storedSession($id), 'The session was not written.');

        foreach ($queries as $sql) {
            $this->assertStringStartsWith('select', $sql, 'A picture only reads.');
            $this->assertStringNotContainsString('cache_locks', $sql);
        }

        // The session, the person, her permissions and roles, the piece, the
        // photograph. (Before D-288 there were also the turn's lock, taken and
        // let go, the check for a replaced session, and the session's write.)
        $this->assertCount(6, $queries, implode("\n", $queries));
    }

    public function test_the_source_download_only_reads_the_session_too(): void
    {
        $id = $this->signedIn($this->editor);
        $before = $this->storedSession($id);
        $this->assertTrue(Cache::lock('session:'.$id)->get());
        Sleep::fake();

        $response = $this->fetch($this->source(), $id);

        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        Sleep::assertNeverSlept();
        $this->assertEquals($before, $this->storedSession($id));
    }

    public function test_other_studio_requests_still_take_turns_and_write_the_session(): void
    {
        $id = $this->signedIn($this->editor);
        $queries = [];

        $this->freshRequest();
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->withCookie($this->cookieName(), $id)
            ->getJson("/studio/artwork/{$this->piece->id}/photos/{$this->photo->id}")
            ->assertOk()
            ->assertCookie($this->cookieName());

        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_contains($sql, 'cache_locks')), 'The turn was taken.');
        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'update `sessions`')), 'The session was written.');
    }

    public function test_a_signed_out_session_gets_no_picture(): void
    {
        $id = $this->signedIn($this->editor);
        $this->fetch($this->picture(), $id)->assertOk();

        // She signs out in this browser (Fortify; the session is ended).
        $this->freshRequest();
        $this->withCookie($this->cookieName(), $id)->post('/logout');
        $this->assertNull($this->storedSession($id));

        $this->fetch($this->picture(), $id)->assertRedirect();
        $this->fetch($this->picture(), $id, json: true)->assertUnauthorized();
        $this->fetch($this->source(), $id, json: true)->assertUnauthorized();
        $this->assertNull($this->storedSession($id), 'The ended session was not brought back.');
    }

    public function test_an_expired_session_gets_no_picture_and_is_not_extended(): void
    {
        $id = $this->signedIn($this->editor);
        $stale = now()->subMinutes((int) config('session.lifetime') + 1)->getTimestamp();
        DB::table('sessions')->where('id', $id)->update(['last_activity' => $stale]);

        $this->fetch($this->picture(), $id, json: true)->assertUnauthorized();
        $this->assertSame($stale, (int) DB::table('sessions')->where('id', $id)->value('last_activity'));
    }

    public function test_a_disabled_person_gets_no_picture_and_her_next_page_signs_her_out(): void
    {
        $id = $this->signedIn($this->editor);
        $before = $this->storedSession($id);
        $this->editor->forceFill(['disabled_at' => now()])->save();

        $this->fetch($this->picture(), $id, json: true)->assertUnauthorized();
        $this->fetch($this->picture(), $id)->assertRedirect(route('login'));
        $this->assertEquals($before, $this->storedSession($id), 'The picture wrote nothing.');

        $this->freshRequest();
        $this->withCookie($this->cookieName(), $id)->get('/studio')->assertRedirect(route('login'));
        $this->assertNull($this->storedSession($id), 'The page signed her out.');
    }

    public function test_a_revoked_permission_takes_effect_on_the_next_picture(): void
    {
        $id = $this->signedIn($this->editor);
        $this->fetch($this->picture(), $id)->assertOk();

        $this->editor->syncRoles([]);

        $this->fetch($this->picture(), $id, json: true)->assertForbidden();
        $this->fetch($this->source(), $id, json: true)->assertForbidden();
    }

    public function test_a_session_replaced_by_signing_in_again_gets_no_picture_from_the_old_cookie(): void
    {
        // Signing in replaces the session and ends the old one
        // (SessionGuard::login). A picture that arrives with the old cookie
        // is refused, and sends no cookie that could undo the new session.
        $old = $this->signedIn($this->editor);
        $this->freshRequest();
        $session = app('session')->driver();
        $session->setId($old);
        $session->start();
        $session->migrate(true);
        $session->save();

        $this->fetch($this->picture(), $old, json: true)->assertUnauthorized();
        $this->fetch($this->picture(), $session->getId())->assertOk();
    }

    public function test_remember_me_does_not_sign_anyone_in_through_a_picture(): void
    {
        $this->editor->forceFill(['remember_token' => $token = Str::random(60)])->save();
        $guard = Auth::guard('web');
        $this->assertInstanceOf(SessionGuard::class, $guard);
        $recaller = $guard->getRecallerName();
        $sessions = DB::table('sessions')->count();
        $this->freshRequest();

        $response = $this->withCookie($recaller, $this->editor->id.'|'.$token.'|'.$this->editor->getAuthPassword())
            ->getJson($this->picture());

        $response->assertUnauthorized();
        $this->assertSame([], $response->headers->getCookies());
        $this->assertSame($sessions, DB::table('sessions')->count(), 'No session was started.');
        $this->assertSame($token, $this->editor->fresh()?->getRememberToken());
    }

    public function test_the_gate_is_ready_before_any_permission_is_checked(): void
    {
        // spatie/laravel-permission empties what it has loaded when the Gate
        // is first resolved; the application resolves it as it boots, so no
        // request loads the permissions twice (AppServiceProvider, D-288).
        $this->assertTrue($this->createApplication()->resolved(GateContract::class));
    }

    public function test_a_picture_reads_the_permission_cache_once(): void
    {
        $id = $this->signedIn($this->editor);
        // As in a new PHP process on a running site: the permissions in the
        // database store (it chose its store before setUp changed it), none
        // loaded yet.
        $registrar = app(PermissionRegistrar::class);
        $registrar->initializeCache();
        $registrar->getPermissions();
        $registrar->clearPermissionsCollection();
        $queries = [];
        $bindings = [];
        DB::listen(function (QueryExecuted $query) use (&$bindings): void {
            if (str_starts_with($query->sql, 'select')) {
                $bindings[] = implode(' ', array_map(fn ($b) => is_scalar($b) ? (string) $b : '', $query->bindings));
            }
        });

        $this->fetch($this->picture(), $id, $queries)->assertOk();

        $this->assertCount(1, array_filter($bindings, fn (string $b) => str_contains($b, 'spatie.permission.cache')));
        $this->assertCount(7, $queries, 'With the permission cache read: '.implode("\n", $queries));
    }

    public function test_the_read_only_routes_are_exactly_the_private_file_routes(): void
    {
        $files = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => in_array($route->getActionName(), [
                PhotoController::class.'@size',
                PhotoController::class.'@source',
            ], true))
            ->map(fn (RoutingRoute $route) => (string) $route->getName())
            ->sort()
            ->values()
            ->all();

        $this->assertSame($files, collect(StartSession::READ_ONLY_ROUTES)->sort()->values()->all());

        foreach ($files as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $this->assertSame(['GET', 'HEAD'], $route->methods(), "{$name} only reads.");
        }
    }
}
