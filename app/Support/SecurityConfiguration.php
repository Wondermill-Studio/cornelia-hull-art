<?php

namespace App\Support;

use App\Photos\PhotoDisks;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FailoverStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository as Config;
use RuntimeException;
use Throwable;

/**
 * Settings the studio's security depends on, checked every time the
 * application starts (AppServiceProvider::boot), so that a wrong one stops
 * it rather than quietly turning a protection off (security review A7).
 *
 * Everywhere but local development and the PHP tests (so production, a
 * staging site and the browser-testing instance, APP_ENV=e2e):
 *
 * - session.driver is "database". RevokeAccess ends sessions by deleting
 *   their rows; with any other driver a turned-off account, an owner's reset
 *   or a new password would leave every session open.
 * - app.url (APP_URL) is an http:// or https:// address. Emailed links are
 *   built from it (SiteAddress::pin); without it they would follow the Host
 *   header of whoever made the request.
 * - The cache store the rate limiter counts in (cache.limiter, else the
 *   default) keeps its counts between requests: not "array" or "null",
 *   which would let every limit on guessing through, nor a "failover"
 *   store that could fall back to one of them.
 * - session.block is on and its cache store (session.block_store, else the
 *   default) can hold atomic locks shared by every request, with the same
 *   exclusions (D-111: requests of one session run one at a time).
 * - The session lock outlasts any request: session.block_lock_seconds is
 *   longer than session.block_wait_seconds, and at least
 *   LOCK_MARGIN_SECONDS longer than the timeout of every SMTP mailer, which
 *   must be set (emails are sent during the request; config/session.php).
 * - The photo disks are kept apart (App\Photos\PhotoDisks): the originals,
 *   derivatives, temp and public disks and the public photo folder are
 *   local, and none is, contains, or lies inside another. Otherwise
 *   withdrawing or reconciling public photographs could delete a source.
 *
 * In production also:
 *
 * - APP_URL is https://;
 * - session.secure is true (the session cookie is sent over HTTPS only);
 * - app.debug is false (error pages would show the code and settings).
 *
 * Messages name the setting, never its value.
 *
 * Who is stopped. A web request, and the long-running workers (queue,
 * scheduler) that send the studio's emails and run its jobs, get an
 * exception: nothing runs with the protection off. Any other artisan command
 * prints the problems loudly on the error output and carries on, because
 * those are the commands that put a configuration right (config:clear,
 * optimize:clear, a deploy's migrate), and refusing them would turn a wrong
 * setting into a site that cannot be repaired from the command line.
 */
final class SecurityConfiguration
{
    /** Where these rules are relaxed: the developer's machine and PHPUnit. */
    public const RELAXED = ['local', 'testing'];

    /** Console commands that are refused like web requests. */
    public const WORKER_COMMANDS = ['queue:work', 'queue:listen', 'schedule:run', 'schedule:work'];

    /**
     * How much longer than the mail server's timeout the session lock must
     * last: the rest of the request, and more than one slow step with the
     * mail server, have to fit in it too.
     */
    public const LOCK_MARGIN_SECONDS = 10;

    /** How deep "failover" stores may be nested in one another. */
    private const FAILOVER_DEPTH = 3;

    /**
     * @return list<string>
     */
    public static function problems(string $environment, Config $config, CacheFactory $cache): array
    {
        if (in_array($environment, self::RELAXED, true)) {
            return [];
        }

        $problems = [];

        if ($config->get('session.driver') !== 'database') {
            $problems[] = 'session.driver (SESSION_DRIVER) must be "database": signing someone out everywhere only works on sessions stored in the database.';
        }

        $url = $config->get('app.url');
        $scheme = is_string($url) && $url !== '' ? parse_url($url, PHP_URL_SCHEME) : null;

        if (! in_array($scheme, ['http', 'https'], true)) {
            $problems[] = 'app.url (APP_URL) must be the site\'s address, starting with http:// or https://: emailed links are built from it.';
        }

        /** @var string|null $limiterStore */
        $limiterStore = $config->get('cache.limiter');

        if (! self::sharedStore($config, $cache, $limiterStore, locks: false)) {
            $problems[] = 'The cache store used for rate limits (cache.limiter, else CACHE_STORE) must keep its counts between requests: not "array" or "null", nor a "failover" store that includes one of them.';
        }

        /** @var string|null $blockStore */
        $blockStore = $config->get('session.block_store');

        if ($config->get('session.block') !== true || ! self::sharedStore($config, $cache, $blockStore, locks: true)) {
            $problems[] = 'session.block (SESSION_BLOCK) must be on, with a cache store that supports atomic locks (session.block_store, else CACHE_STORE): not "array" or "null", nor a "failover" store that includes one of them.';
        }

        array_push($problems, ...self::lockTimingProblems($config));
        array_push($problems, ...PhotoDisks::problems());

        if ($environment !== 'production') {
            return $problems;
        }

        if ($scheme !== 'https') {
            $problems[] = 'app.url (APP_URL) must start with https:// in production.';
        }

        if ($config->get('session.secure') !== true) {
            $problems[] = 'session.secure (SESSION_SECURE_COOKIE) must be true in production.';
        }

        if ((bool) $config->get('app.debug')) {
            $problems[] = 'app.debug (APP_DEBUG) must be false in production.';
        }

        return $problems;
    }

    /**
     * Throws for web requests and workers; warns and carries on for any
     * other console command.
     *
     * @param  callable(string): void  $warn
     *
     * @throws RuntimeException
     */
    public static function enforce(
        string $environment,
        Config $config,
        CacheFactory $cache,
        bool $console,
        bool $worker,
        callable $warn,
    ): void {
        $problems = self::problems($environment, $config, $cache);

        if ($problems === []) {
            return;
        }

        $message = sprintf(
            'The application will not run: its security settings are not safe for the "%s" environment. %s',
            $environment,
            implode(' ', $problems),
        );

        if ($console && ! $worker) {
            $warn($message);

            return;
        }

        throw new RuntimeException($message);
    }

    /**
     * The session lock must not expire while its request still runs: then
     * the next request of the session would start alongside it.
     *
     * @return list<string>
     */
    private static function lockTimingProblems(Config $config): array
    {
        $problems = [];
        $lock = $config->get('session.block_lock_seconds');
        $wait = $config->get('session.block_wait_seconds');
        $lockSeconds = is_numeric($lock) ? (float) $lock : null;

        if ($lockSeconds === null || ! is_numeric($wait) || $lockSeconds <= (float) $wait) {
            $problems[] = 'session.block_lock_seconds (SESSION_BLOCK_LOCK_SECONDS) must be longer than session.block_wait_seconds.';
        }

        /** @var array<string, mixed> $mailers */
        $mailers = (array) $config->get('mail.mailers', []);

        foreach ($mailers as $name => $mailer) {
            if (! is_array($mailer) || ($mailer['transport'] ?? null) !== 'smtp') {
                continue;
            }

            $setting = sprintf('mail.mailers.%s.timeout%s', $name, $name === 'smtp' ? ' (MAIL_TIMEOUT)' : '');
            $timeout = $mailer['timeout'] ?? null;

            if (! is_numeric($timeout) || (float) $timeout <= 0) {
                $problems[] = $setting.' must be set to a number of seconds: emails are sent while a request holds its session\'s lock.';
            } elseif ($lockSeconds === null || $lockSeconds < (float) $timeout + self::LOCK_MARGIN_SECONDS) {
                $problems[] = sprintf(
                    'session.block_lock_seconds (SESSION_BLOCK_LOCK_SECONDS) must be at least %d seconds longer than %s.',
                    self::LOCK_MARGIN_SECONDS,
                    $setting,
                );
            }
        }

        return $problems;
    }

    /**
     * Whether a cache store (by name; null for the default) keeps what it
     * holds between requests and, with $locks, can hold atomic locks: not
     * "array" or "null", and for a "failover" store, none of the stores it
     * may fall back to is either.
     */
    private static function sharedStore(Config $config, CacheFactory $cache, ?string $name, bool $locks, int $depth = 0): bool
    {
        $name ??= $config->get('cache.default');

        if (! is_string($name) || $name === '' || $depth > self::FAILOVER_DEPTH) {
            return false;
        }

        try {
            $store = $cache->store($name)->getStore();
        } catch (Throwable) {
            return false;
        }

        if ($store instanceof ArrayStore || $store instanceof NullStore || ($locks && ! $store instanceof LockProvider)) {
            return false;
        }

        if (! $store instanceof FailoverStore) {
            return true;
        }

        $members = $config->get("cache.stores.{$name}.stores");

        if (! is_array($members) || $members === []) {
            return false;
        }

        foreach ($members as $member) {
            if (! is_string($member) || ! self::sharedStore($config, $cache, $member, $locks, $depth + 1)) {
                return false;
            }
        }

        return true;
    }
}
