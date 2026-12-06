<?php

namespace App\Providers;

use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\PhotoConverter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The photo pipeline's wiring (work package 6): the converter with its
 * limits from config/photos.php, and the rate limits of the two upload
 * steps.
 */
class PhotoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Built afresh each time, from the configuration of the moment.
        $this->app->bind(PhotoConverter::class, fn () => new PhotoConverter(ConversionOptions::fromConfig()));
    }

    public function boot(): void
    {
        // Tickets: per person (the route is signed in).
        RateLimiter::for('photo-tickets', fn (Request $request) => Limit::perMinute(max(1, (int) config('photos.upload.tickets_per_minute', 60)))
            ->by('photo-tickets|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Files: per network address, since the route has no session; the
        // ticket is checked inside.
        RateLimiter::for('photo-uploads', fn (Request $request) => Limit::perMinute(max(1, (int) config('photos.upload.uploads_per_minute', 60)))
            ->by('photo-uploads|'.$request->ip()));
    }
}
