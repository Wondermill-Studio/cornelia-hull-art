<?php

namespace App\Providers;

use App\Database\RetryingMariaDbConnector;
use App\Http\Middleware\ConfirmSubmissions;
use App\Http\Middleware\StartSession;
use App\Listeners\Shop\SendOrderEmails;
use App\Notifications\PasswordResetEmail;
use App\Payments\Gateways;
use App\Payments\PaymentGateway;
use App\Security\MailOnlyTo;
use App\Support\SecurityConfiguration;
use App\Support\SiteAddress;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The session middleware that keeps tokens out of the stored session
        // (bootstrap/app.php) is built as the framework builds its own
        // (Illuminate\Session\SessionServiceProvider): one instance, with
        // the cache it needs for session blocking (->block()).
        $this->app->singleton(StartSession::class, fn (Application $app) => new StartSession(
            $app->make(SessionManager::class),
            fn () => $app->make(CacheFactory::class),
        ));

        // The payment gateway in use (config/shop.php), made when it is
        // first asked for and not before: a site that cannot take payment
        // (no keys yet, in production) still serves everything else.
        $this->app->bind(PaymentGateway::class, fn (Application $app) => $app->make(Gateways::class)->current());

        // MariaDB connections retry briefly when the host refuses a new
        // connection for a moment (config/database.php, connect_retry).
        $this->app->bind('db.connector.mariadb', RetryingMariaDbConnector::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Refuses to serve with a setting that would quietly turn a
        // protection off; other artisan commands only warn, so the
        // configuration can still be put right.
        SecurityConfiguration::enforce(
            (string) $this->app->environment(),
            $this->app->make(ConfigRepository::class),
            $this->app->make(CacheFactory::class),
            console: $this->app->runningInConsole(),
            worker: $this->app->runningConsoleCommand(SecurityConfiguration::WORKER_COMMANDS),
            warn: function (string $message): void {
                fwrite(STDERR, PHP_EOL.'ERROR: '.$message.PHP_EOL.PHP_EOL);
            },
        );

        $this->configureDefaults();

        // spatie/laravel-permission empties the permissions it has loaded
        // when the Gate is first resolved. A studio request resolves it only
        // at its second permission check (PermissionMiddleware's canAny),
        // after EnsureCanUseStudio has loaded them, so each request read the
        // permission cache twice. Resolved here, before any check, it is read
        // once (D-288).
        $this->app->make(GateContract::class);

        // The router prepares a route's answer first when its controller
        // returns, inside the route's middleware: the sign that the request
        // was carried out, for ConfirmSubmissions.
        Event::listen(ResponsePrepared::class, function (ResponsePrepared $event): void {
            $event->request->attributes->set(ConfirmSubmissions::ANSWERED, true);
        });

        SiteAddress::pin((string) $this->app->environment(), config('app.url'), $this->app->runningInConsole());

        // "Forgot your password?" email in the studio's words.
        PasswordResetEmail::register();

        // On a staging site, mail only to the addresses named in
        // MAIL_ONLY_TO; without the setting it does nothing.
        $this->app->singleton(MailOnlyTo::class);
        Event::listen(MessageSending::class, [MailOnlyTo::class, 'handle']);

        // "Cancel this order" on a buyer's own page asks the payment
        // provider to close a page each time: a few a minute from one
        // network address, and for one order.
        RateLimiter::for('order-cancel', fn (Request $request): array => [
            Limit::perMinute(10)->by('order-cancel|'.$request->ip()),
            Limit::perMinute(4)->by('order-cancel|order|'.hash('sha256', (string) $request->route('token'))),
        ]);

        // "Go to the payment page" on a buyer's own order page: like "Pay for
        // this" on a quote's, each press may ask the payment provider
        // for a page.
        RateLimiter::for('order-pay', fn (Request $request): array => [
            Limit::perMinute(max(1, (int) config('shop.checkout.pay_per_minute', 12)))->by('order-pay|'.$request->ip()),
            Limit::perMinute(max(1, (int) config('shop.checkout.pay_per_minute', 12)))->by('order-pay|order|'.hash('sha256', (string) $request->route('token'))),
        ]);

        // The studio's own limits, each counted for one person and one
        // button. (Written as `throttle:N,1` they were all counted
        // together for each person, so one button's presses used up
        // another's.)
        $perPerson = fn (string $name, int $aMinute): Closure => fn (Request $request): Limit => Limit::perMinute($aMinute)
            ->by($name.'|'.($request->route()?->getName() ?? $request->path()).'|'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // "Check this payment again": each press asks the payment provider.
        RateLimiter::for('studio-order-check', $perPerson('studio-order-check', 20));
        // Changing one's own email or password, and confirming a new email.
        RateLimiter::for('studio-account-change', $perPerson('studio-account-change', 6));
        // Invitations and set-up links: each sends an email.
        RateLimiter::for('studio-people-email', $perPerson('studio-people-email', 10));

        // "Pay for this" on a quote's page: a press that finds the
        // quote's order writes nothing, but each may ask the payment
        // provider for a page.
        RateLimiter::for('quote-pay', fn (Request $request): array => [
            Limit::perMinute(max(1, (int) config('shop.quotes.pay_per_minute', 12)))->by('quote-pay|'.$request->ip()),
            Limit::perMinute(max(1, (int) config('shop.quotes.pay_per_minute', 12)))->by('quote-pay|quote|'.hash('sha256', (string) $request->route('token'))),
        ]);

        // "Send to the buyer" and "Withdraw this quote" in the studio: each
        // may email a stranger and ask the payment provider to close a
        // page. Counted per person, apart from every other limit.
        RateLimiter::for('quote-send', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('shop.quotes.sends_per_minute', 20)))
            ->by('quote-send|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // The emails that follow an order being paid, refunded or in need
        // of attention (plan section 12).
        Event::subscribe(SendOrderEmails::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
