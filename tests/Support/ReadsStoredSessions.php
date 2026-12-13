<?php

namespace Tests\Support;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;

/**
 * The sessions stored in the database, decoded, for tests that check a
 * secret never reaches them.
 *
 * Call storeSessionsInDatabase() before the first request. It switches to
 * the database driver, as production uses, and makes every request save its
 * session as a real one would. (A test runs every request through one
 * session handler; after its first save the handler believes its row exists
 * and only ever updates, so a request under a new session id would store
 * nothing, and a search of the table would prove nothing. A real request
 * starts with a fresh handler.)
 *
 * The payload column is base64: storedSessions() decodes it.
 */
trait ReadsStoredSessions
{
    protected function storeSessionsInDatabase(): void
    {
        config(['session.driver' => 'database']);

        $this->app['events']->listen(RequestHandled::class, function (): void {
            $handler = $this->app['session']->driver()->getHandler();

            if ($handler instanceof DatabaseSessionHandler) {
                $handler->setExists(false);
            }
        });
    }

    protected function storedSessions(): string
    {
        $payloads = DB::table('sessions')->pluck('payload');
        $this->assertNotEmpty($payloads, 'No session was stored, so the search would prove nothing.');

        return $payloads->map(function (mixed $payload): string {
            $decoded = base64_decode((string) $payload, true);
            $this->assertIsString($decoded, 'A stored session could not be decoded.');
            $this->assertStringContainsString('_token', $decoded, 'A stored session did not decode to a session.');

            return $decoded;
        })->implode("\n");
    }
}
