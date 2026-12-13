<?php

namespace App\Payments\Stripe;

use App\Payments\Exceptions\GatewayNotAvailable;
use App\Support\DeploymentTarget;
use Illuminate\Contracts\Config\Repository as Config;
use SensitiveParameter;

/**
 * Stripe's settings (config/shop.php, `shop.stripe`), checked before they
 * are used. The keys come from Doppler by way of the environment and are
 * never written anywhere by the site: this object does not print them
 * (__debugInfo), and nothing here puts one in a message.
 *
 * **Which keys may be used where.** A key says which of Stripe's two
 * worlds it belongs to by how it begins: `sk_test_` and `rk_test_` are a
 * sandbox's (no money moves), `sk_live_` and `rk_live_` are live
 * (https://docs.stripe.com/keys, read 8 December 2026). The site says
 * which world it means to be in with `shop.stripe.mode` (STRIPE_MODE), and
 * the two must agree:
 *
 * - Anywhere that is not production, only test keys are accepted, whatever
 *   the mode says. A live key on a developer's machine is refused.
 * - In production the mode must be stated outright, "test" or "live";
 *   there is no default. Staging runs as production
 *   (docs/staging-plan.md), so it states "test"; the live site will state
 *   "live" when live payments are authorised, which they are not yet
 *   (D-164). A live key where the mode says "test" is refused, and so is a
 *   test key where it says "live": the first would take real money on
 *   staging, the second would hand out goods for test cards.
 *
 * A signing secret for Stripe's messages is required as well: a site that
 * takes payment and cannot hear of it is not allowed to start.
 */
final readonly class StripeConfig
{
    public const TEST = 'test';

    public const LIVE = 'live';

    /**
     * @param  list<string>  $webhookSecrets  The current signing secret, then the previous one if there is one (rotation).
     * @param  list<string>  $paymentMethods  Stripe's names for the ways of paying the page may offer.
     */
    private function __construct(
        #[SensitiveParameter] private string $secret,
        #[SensitiveParameter] private array $webhookSecrets,
        public string $mode,
        public array $paymentMethods,
        public int $toleranceSeconds,
        public int $connectSeconds,
        public int $totalSeconds,
        public int $lookupPages,
        public ?string $taxCode,
    ) {}

    /**
     * @throws GatewayNotAvailable With the reason, naming settings and never their values.
     */
    public static function from(Config $config, bool $production): self
    {
        $secret = self::text($config->get('shop.stripe.secret'));
        $stated = strtolower(self::text($config->get('shop.stripe.mode')));
        $signing = array_values(array_filter([
            self::text($config->get('shop.stripe.webhook_secret')),
            self::text($config->get('shop.stripe.webhook_secret_previous')),
        ], fn (string $one): bool => $one !== ''));

        if ($secret === '') {
            throw new GatewayNotAvailable(
                'Stripe\'s secret key is not set (STRIPE_SECRET).',
                'The payment provider\'s secret key is not set.',
            );
        }

        $of = self::modeOfKey($secret);

        if ($of === null) {
            throw new GatewayNotAvailable(
                'STRIPE_SECRET is not a Stripe secret or restricted key: those begin with sk_test_, rk_test_, sk_live_ or rk_live_.',
                'The payment provider\'s secret key is not of the right kind.',
            );
        }

        if (! in_array($stated, ['', self::TEST, self::LIVE], true)) {
            throw new GatewayNotAvailable(
                'STRIPE_MODE must be "test" or "live".',
                'The payment provider\'s mode is not set to "test" or "live".',
            );
        }

        if (! $production && $of !== self::TEST) {
            throw new GatewayNotAvailable(
                'A live Stripe key is set on a site that is not production. Only test keys (sk_test_, rk_test_) may be used here.',
                'A live payment key is set on a site that is not the live site. Only test keys may be used here.',
            );
        }

        if ($production && $stated === '') {
            throw new GatewayNotAvailable(
                'In production STRIPE_MODE must say outright whether this site uses Stripe\'s test keys ("test", as staging does) or its live keys ("live").',
                'It has not been stated whether this site takes test payments or real ones.',
            );
        }

        $mode = $stated === '' ? self::TEST : $stated;

        if (! $production && $mode !== self::TEST) {
            throw new GatewayNotAvailable(
                'STRIPE_MODE is "live" on a site that is not production. Live payments can only be taken in production.',
                'This site is set to take real payments, and it is not the live site.',
            );
        }

        // Staging runs as production too; only the target tells it from the
        // live site (D-271). Live keys need SITE_TARGET=production said
        // outright, so a host that forgets it cannot take real payments.
        if (($of === self::LIVE || $stated === self::LIVE) && DeploymentTarget::from($config) !== DeploymentTarget::PRODUCTION) {
            throw new GatewayNotAvailable(
                'Live Stripe keys and STRIPE_MODE=live are refused unless SITE_TARGET is "production". Staging takes test payments only.',
                'This site is set up for real payments, and it is not the live site.',
            );
        }

        if ($of !== $mode) {
            throw new GatewayNotAvailable(
                $mode === self::TEST
                    ? 'STRIPE_MODE is "test" and STRIPE_SECRET is a live key. A live key is never used where test payments are meant.'
                    : 'STRIPE_MODE is "live" and STRIPE_SECRET is a test key. A test key is never used where real payments are meant.',
                $mode === self::TEST
                    ? 'A live payment key is set where only test payments are meant.'
                    : 'A test payment key is set where real payments are meant.',
            );
        }

        if ($signing === [] || self::text($config->get('shop.stripe.webhook_secret')) === '') {
            throw new GatewayNotAvailable(
                'The signing secret for Stripe\'s messages is not set (STRIPE_WEBHOOK_SECRET).',
                'The secret that proves the payment provider\'s messages are genuine is not set.',
            );
        }

        $methods = $config->get('shop.stripe.payment_methods');
        $methods = array_values(array_filter(is_array($methods) ? $methods : [], fn (mixed $one): bool => is_string($one) && preg_match('/\A[a-z_]{2,40}\z/', $one) === 1));
        $taxCode = self::text($config->get('shop.stripe.tax_code'));

        return new self(
            secret: $secret,
            webhookSecrets: $signing,
            mode: $mode,
            paymentMethods: $methods === [] ? ['card'] : $methods,
            toleranceSeconds: max(1, (int) $config->get('shop.stripe.webhook_tolerance_seconds', 300)),
            connectSeconds: max(1, (int) $config->get('shop.gateway_timeouts.connect_seconds', 3)),
            totalSeconds: max(1, (int) $config->get('shop.gateway_timeouts.total_seconds', 10)),
            lookupPages: max(1, (int) $config->get('shop.stripe.lookup_pages', 5)),
            taxCode: $taxCode === '' ? null : $taxCode,
        );
    }

    /** "test" or "live" by how a key begins; null if it is no secret or restricted key at all. */
    public static function modeOfKey(#[SensitiveParameter] string $key): ?string
    {
        return match (true) {
            str_starts_with($key, 'sk_test_'), str_starts_with($key, 'rk_test_') => self::TEST,
            str_starts_with($key, 'sk_live_'), str_starts_with($key, 'rk_live_') => self::LIVE,
            default => null,
        };
    }

    /** For the one place that sends it (StripeClient). */
    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * For the one place that checks a signature (WebhookSignature).
     *
     * @return list<string>
     */
    public function webhookSecrets(): array
    {
        return $this->webhookSecrets;
    }

    public function live(): bool
    {
        return $this->mode === self::LIVE;
    }

    /**
     * Never the keys, in a dump or a log by mistake.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['mode' => $this->mode, 'secret' => '(not shown)', 'webhookSecrets' => '('.count($this->webhookSecrets).', not shown)'];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
