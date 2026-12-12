<?php

namespace Tests\Feature\Deployment;

use App\Enums\SettingKey;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\PaymentGateway;
use App\Payments\Stripe\StripeGateway;
use App\Support\DeploymentTarget;
use App\Support\MailReadiness;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Shop\FakeStripe;
use Tests\TestCase;

/**
 * The deployment target (D-271): what staging and production each allow,
 * whatever APP_ENV says, and the commands that check and mark a target.
 * Every key here is a placeholder that is no key.
 */
class DeploymentTargetTest extends TestCase
{
    use RefreshDatabase;

    private const LIVE_KEY = 'sk_live_PLACEHOLDER';

    /**
     * A hosted target set up as it should be; $changes alter it.
     *
     * @param  array<string, mixed>  $changes
     */
    private function hosted(string $target, array $changes = []): void
    {
        $this->app['env'] = 'production';

        config([
            'site.target' => $target,
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'app.url' => 'https://'.config('site.target_hosts.'.$target),
            'inertia.ssr.enabled' => false,
            'site.allow_indexing' => $target === DeploymentTarget::PRODUCTION,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.mail-provider.net',
            'mail.from.address' => 'studio@corneliahull.com',
            'mail.from.name' => 'Cornelia Hull',
            'site.mail.only_to' => $target === DeploymentTarget::STAGING ? 'owner@corneliahull.com' : null,
            'shop.gateway' => null,
            'shop.stripe.secret' => FakeStripe::KEY,
            'shop.stripe.mode' => 'test',
            'shop.stripe.webhook_secret' => FakeStripe::WEBHOOK_SECRET,
            ...$changes,
        ]);
    }

    private function refusal(): string
    {
        try {
            app(PaymentGateway::class);
        } catch (GatewayNotAvailable $why) {
            return $why->getMessage();
        }

        $this->fail('A gateway was to be had.');
    }

    public function test_live_payments_need_the_production_target_said_outright(): void
    {
        foreach ([DeploymentTarget::STAGING, DeploymentTarget::DEVELOPMENT, '', 'prod'] as $target) {
            $this->hosted(DeploymentTarget::STAGING, ['site.target' => $target, 'shop.stripe.secret' => self::LIVE_KEY, 'shop.stripe.mode' => 'live']);
            $this->assertStringContainsString('unless SITE_TARGET is "production"', $this->refusal(), $target);

            // A live key where the mode says test is refused just the same.
            $this->hosted(DeploymentTarget::STAGING, ['site.target' => $target, 'shop.stripe.secret' => self::LIVE_KEY]);
            $this->assertStringContainsString('unless SITE_TARGET is "production"', $this->refusal(), $target);
        }

        $this->hosted(DeploymentTarget::STAGING);
        $this->assertInstanceOf(StripeGateway::class, app(PaymentGateway::class));

        $this->hosted(DeploymentTarget::PRODUCTION, ['shop.stripe.secret' => self::LIVE_KEY, 'shop.stripe.mode' => 'live']);
        $this->assertInstanceOf(StripeGateway::class, app(PaymentGateway::class));
    }

    public function test_mail_is_restricted_on_staging_and_never_on_production(): void
    {
        $this->hosted(DeploymentTarget::STAGING);
        $this->assertSame([], app(MailReadiness::class)->faults());

        $this->hosted(DeploymentTarget::STAGING, ['site.mail.only_to' => null]);
        $this->assertContains('MAIL_ONLY_TO is empty on staging (SITE_TARGET=staging): a private staging site writes only to the addresses listed there.', app(MailReadiness::class)->faults());

        $this->hosted(DeploymentTarget::PRODUCTION);
        $this->assertSame([], app(MailReadiness::class)->faults());

        $this->hosted(DeploymentTarget::PRODUCTION, ['site.mail.only_to' => 'owner@corneliahull.com']);
        $this->assertStringContainsString('MAIL_ONLY_TO is set on the production site', implode("\n", app(MailReadiness::class)->faults()));

        $this->hosted(DeploymentTarget::PRODUCTION, ['site.target' => null]);
        $this->assertStringContainsString('SITE_TARGET is not "staging" or "production"', implode("\n", app(MailReadiness::class)->faults()));
    }

    public function test_a_well_set_up_staging_target_passes_its_check(): void
    {
        $this->hosted(DeploymentTarget::STAGING);
        $this->artisan('site:mark-target')->assertSuccessful();

        $this->artisan('site:check-target')
            ->expectsOutputToContain('Target: staging')
            ->expectsOutputToContain('Server rendering is off (D-282).')
            ->expectsOutputToContain('Payments: Stripe in test mode.')
            ->expectsOutputToContain('Database: marked as staging\'s.')
            ->expectsOutputToContain('Nothing wrong was found.')
            ->assertSuccessful();
    }

    public function test_staging_may_start_with_no_payment_gateway_while_the_shop_is_off(): void
    {
        // How staging is first installed: Stripe's test keys come later.
        $this->hosted(DeploymentTarget::STAGING, ['shop.stripe.secret' => null, 'shop.stripe.webhook_secret' => null]);
        $this->artisan('site:mark-target')->assertSuccessful();
        $this->assertFalse(app(SiteSettings::class)->shopEnabled());

        $this->artisan('site:check-target')
            ->expectsOutputToContain('Payments: none can be taken. No payment gateway is set and the shop is off')
            ->expectsOutputToContain('Nothing wrong was found.')
            ->assertSuccessful();

        // No payment can begin: the fake gateway is refused in production.
        $this->assertStringContainsString('cannot be used in production', $this->refusal());

        // The shop on without a gateway is a fault (it cannot be turned on
        // from the studio; here it is forced).
        DB::table('settings')->updateOrInsert(['key' => SettingKey::ShopEnabled->value], ['value' => json_encode('1')]);
        app()->forgetInstance(SiteSettings::class);
        $this->artisan('site:check-target')->expectsOutputToContain('Payments: The fake payment gateway cannot be used in production')->assertFailed();
    }

    public function test_a_named_gateway_or_a_stripe_key_is_never_excused_by_the_shop_being_off(): void
    {
        $this->hosted(DeploymentTarget::STAGING, ['shop.stripe.secret' => null, 'shop.gateway' => 'fake']);
        $this->artisan('site:check-target')->expectsOutputToContain('Payments: The fake payment gateway cannot be used in production')->assertFailed();

        $this->hosted(DeploymentTarget::STAGING, ['shop.stripe.secret' => self::LIVE_KEY, 'shop.stripe.mode' => 'live']);
        $this->artisan('site:check-target')->expectsOutputToContain('unless SITE_TARGET is "production"')->assertFailed();
    }

    public function test_each_wrong_setting_is_a_fault(): void
    {
        $cases = [
            'SITE_TARGET names no target' => [DeploymentTarget::STAGING, ['site.target' => 'stage']],
            'APP_DEBUG is on' => [DeploymentTarget::STAGING, ['app.debug' => true]],
            'APP_KEY is not set' => [DeploymentTarget::STAGING, ['app.key' => '']],
            'APP_URL must be https://staging.corneliahull.com' => [DeploymentTarget::STAGING, ['app.url' => 'https://corneliahull.com']],
            'APP_URL must be https://corneliahull.com' => [DeploymentTarget::PRODUCTION, ['app.url' => 'http://corneliahull.com']],
            'Server rendering is on' => [DeploymentTarget::PRODUCTION, ['inertia.ssr.enabled' => true]],
            'Search engines are allowed on staging' => [DeploymentTarget::STAGING, ['site.allow_indexing' => true]],
            'MAIL_ONLY_TO is empty on staging' => [DeploymentTarget::STAGING, ['site.mail.only_to' => null]],
            'MAIL_ONLY_TO is set on the production site' => [DeploymentTarget::PRODUCTION, ['site.mail.only_to' => 'owner@corneliahull.com']],
            'unless SITE_TARGET is "production"' => [DeploymentTarget::STAGING, ['shop.stripe.secret' => self::LIVE_KEY, 'shop.stripe.mode' => 'live']],
        ];

        foreach ($cases as $expected => [$target, $changes]) {
            $this->hosted($target, $changes);
            $this->artisan('site:check-target')->expectsOutputToContain($expected)->assertFailed();
        }

        // Both hosted targets run as production.
        $this->hosted(DeploymentTarget::STAGING);
        $this->app['env'] = 'local';
        $this->artisan('site:check-target')->expectsOutputToContain('APP_ENV is not "production"')->assertFailed();
    }

    public function test_a_target_set_up_with_another_ones_database_is_refused(): void
    {
        DB::table('settings')->insert(['key' => DeploymentTarget::MARKER_KEY, 'value' => json_encode('production')]);
        $this->hosted(DeploymentTarget::STAGING);

        $this->artisan('site:check-target')->expectsOutputToContain('it belongs to "production", not to "staging"')->assertFailed();
        $this->artisan('site:mark-target')->expectsOutputToContain('Nothing was changed')->assertFailed();

        $this->assertSame(json_encode('production'), DB::table('settings')->where('key', DeploymentTarget::MARKER_KEY)->value('value'));
    }

    public function test_an_unmarked_hosted_database_is_a_warning_and_marking_is_repeatable(): void
    {
        $this->hosted(DeploymentTarget::PRODUCTION);
        $this->artisan('site:check-target')->expectsOutputToContain('not yet marked')->assertSuccessful();

        $this->artisan('site:mark-target')->assertSuccessful();
        $this->artisan('site:mark-target')->expectsOutputToContain('already marked')->assertSuccessful();
    }

    public function test_json_output_lists_faults_without_secrets(): void
    {
        $this->hosted(DeploymentTarget::STAGING, ['app.debug' => true]);
        $this->artisan('site:check-target', ['--json' => true])->assertFailed();

        $output = $this->withoutMockingConsoleOutput()->artisan('site:check-target', ['--json' => true]);
        $text = Artisan::output();
        $result = json_decode($text, true);

        $this->assertSame(1, $output);
        $this->assertFalse($result['passed']);
        $this->assertSame('staging', $result['target']);
        $this->assertStringNotContainsString(FakeStripe::KEY, $text);
        $this->assertStringNotContainsString(FakeStripe::WEBHOOK_SECRET, $text);
        $this->assertStringNotContainsString(base64_encode(str_repeat('k', 32)), $text);
    }

    public function test_hosted_targets_default_to_no_server_rendering_and_staging_to_no_indexing(): void
    {
        $config = fn (array $env) => $this->withEnvironment($env, fn () => [
            (require config_path('inertia.php'))['ssr']['enabled'],
            (require config_path('site.php'))['allow_indexing'],
        ]);

        // [server rendering, search engines]
        $this->assertSame([false, false], $config(['SITE_TARGET' => 'staging', 'APP_ENV' => 'production', 'INERTIA_SSR_ENABLED' => null, 'SITE_ALLOW_INDEXING' => null]));
        $this->assertSame([false, true], $config(['SITE_TARGET' => 'production', 'APP_ENV' => 'production', 'INERTIA_SSR_ENABLED' => null, 'SITE_ALLOW_INDEXING' => null]));
        // Running as production without saying which target: no search engines (site:check-target fails it anyway).
        $this->assertSame([true, false], $config(['SITE_TARGET' => null, 'APP_ENV' => 'production', 'INERTIA_SSR_ENABLED' => null, 'SITE_ALLOW_INDEXING' => null]));
        // A developer's machine keeps the ability; Inertia renders on the server only if a bundle was built.
        $this->assertSame([true, false], $config(['SITE_TARGET' => null, 'APP_ENV' => 'local', 'INERTIA_SSR_ENABLED' => null, 'SITE_ALLOW_INDEXING' => null]));
        // A later decision can turn it back on explicitly.
        $this->assertSame([true, true], $config(['SITE_TARGET' => 'production', 'APP_ENV' => 'production', 'INERTIA_SSR_ENABLED' => 'true', 'SITE_ALLOW_INDEXING' => null]));
    }

    /**
     * @param  array<string, string|null>  $env
     * @param  callable(): array{bool, bool}  $read
     * @return array{bool, bool}
     */
    private function withEnvironment(array $env, callable $read): array
    {
        $before = [];

        foreach ($env as $name => $value) {
            $before[$name] = $_SERVER[$name] ?? null;
            $value === null ? putenv($name) : putenv($name.'='.$value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;

            if ($value === null) {
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }

        try {
            return $read();
        } finally {
            foreach ($before as $name => $value) {
                $value === null ? putenv($name) : putenv($name.'='.$value);

                if ($value === null) {
                    unset($_ENV[$name], $_SERVER[$name]);
                } else {
                    $_ENV[$name] = $_SERVER[$name] = $value;
                }
            }
        }
    }
}
