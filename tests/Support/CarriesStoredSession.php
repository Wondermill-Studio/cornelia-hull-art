<?php

namespace Tests\Support;

use Illuminate\Session\DatabaseSessionHandler;

/**
 * Makes the next requests run in a session stored in the sessions table, as
 * a browser's would: the test's session is saved as a row of the signed-in
 * person, and its cookie is sent with every following request.
 *
 * Needed with database sessions wherever the code checks that the session
 * making a request still exists (App\Security\FactorEnrolment). Without it,
 * a test request starts a new session id of its own each time, and nothing
 * is stored under it until the request ends, which no real signed-in
 * request does.
 */
trait CarriesStoredSession
{
    protected function withStoredSession(): static
    {
        $session = $this->app['session']->driver();

        if (! $session->isStarted()) {
            $session->start();
        }

        $handler = $session->getHandler();

        if ($handler instanceof DatabaseSessionHandler) {
            $handler->setExists(false);
        }

        $session->save();

        // JSON requests in tests send cookies only "with credentials".
        return $this->withCredentials()->withCookie($session->getName(), $session->getId());
    }
}
