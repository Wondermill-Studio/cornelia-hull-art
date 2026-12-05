<?php

namespace App\Providers;

use App\Testing\BrowserFixturesController;
use App\Testing\BrowserTestingInstance;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

/**
 * Applies only in the isolated browser-testing instance (APP_ENV=e2e). Does
 * nothing in development, tests or production.
 */
class BrowserTestingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! BrowserTestingInstance::active()) {
            return;
        }

        // The instance's throw-away key is generated at start into its own
        // storage root, so every process (server, worker, scheduler and any
        // command run in the container) uses the same one.
        BrowserTestingInstance::loadGeneratedKey();
    }

    public function boot(): void
    {
        if (! BrowserTestingInstance::active()) {
            return;
        }

        // Refuse to serve a request or run a command (migrate:fresh and
        // db:wipe included) against anything but the instance's own data.
        BrowserTestingInstance::assertIsolated();

        // The project folder is shared with the dev stack, so public/hot
        // exists whenever the dev Vite server runs. Point the hot-file check
        // at a path that never exists so this instance always serves the
        // compiled assets in public/build.
        Vite::useHotFile(storage_path('framework/e2e-never-hot'));

        // Records for tests to work on, made and read by the tests
        // themselves. Only ever registered here, after the checks above.
        BrowserFixturesController::routes();
    }
}
