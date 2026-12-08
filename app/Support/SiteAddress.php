<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;

/**
 * Every address the site writes (emailed links above all) starts with the
 * configured APP_URL, never with whatever Host header a request arrived
 * with. Otherwise anyone able to send a request with a Host of their own
 * (to a server that answers any name) could have the studio email a real
 * invitation or set-up link that points at their site, token included.
 *
 * Pinned everywhere except:
 * - local (the dev stack, APP_URL http://corneliahull.localhost:8000): it is
 *   opened under other names too (127.0.0.1, localhost), and links follow the
 *   name used, as before;
 * - testing (PHPUnit): requests are made to http://localhost whatever
 *   APP_URL says; SiteAddressTest pins it explicitly to prove the rule.
 *
 * So production and the browser-testing instance (APP_ENV=e2e, APP_URL
 * http://localhost:8100, the address Playwright opens) are pinned.
 *
 * Only for web requests. On the command line (queue worker, scheduler,
 * artisan) there is no Host header: Laravel already builds addresses from
 * APP_URL. And a pinned root there would leak into code generated at build
 * time: Wayfinder would write absolute addresses into resources/js/routes.
 */
final class SiteAddress
{
    public const UNPINNED = ['local', 'testing'];

    public static function pin(string $environment, mixed $url, bool $console = false): bool
    {
        if ($console || in_array($environment, self::UNPINNED, true) || ! is_string($url) || $url === '') {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        URL::forceRootUrl(rtrim($url, '/'));
        URL::forceScheme($scheme);

        return true;
    }
}
