<?php

namespace App\Payments;

use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Fake\FakeGateway;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;

/**
 * Which payment gateway this site uses (config/shop.php): Stripe where a
 * Stripe secret key is set, the fake one where none is, or whichever
 * `shop.gateway` names.
 *
 * The fake gateway cannot be had in production, however it was asked for:
 * named outright, or by default because no key is set. There the shop then
 * cannot take payment, and says so here, and nothing else on the site is
 * affected: this is only asked when a payment is about to be made, checked
 * or heard of.
 */
final class Gateways
{
    public const STRIPE = 'stripe';

    public const FAKE = 'fake';

    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
    ) {}

    /** The name of the gateway in use, whether or not it can be had. */
    public function name(): string
    {
        $named = $this->config->get('shop.gateway');

        if (is_string($named) && trim($named) !== '') {
            return strtolower(trim($named));
        }

        return filled($this->config->get('shop.stripe.secret')) ? self::STRIPE : self::FAKE;
    }

    /**
     * @throws GatewayNotAvailable
     */
    public function current(): PaymentGateway
    {
        return $this->named($this->name());
    }

    /**
     * A gateway by the name stored with a checkout or a message.
     *
     * @throws GatewayNotAvailable
     */
    public function named(string $name): PaymentGateway
    {
        return match ($name) {
            self::FAKE => $this->fake(),
            self::STRIPE => throw new GatewayNotAvailable('The Stripe gateway is not built yet (Phase 5, work package 8).'),
            default => throw new GatewayNotAvailable('The setting shop.gateway (SHOP_GATEWAY) names a payment gateway that does not exist.'),
        };
    }

    public function taxStrategy(): TaxStrategy
    {
        $strategy = $this->config->get('shop.tax.strategy');

        return (is_string($strategy) ? TaxStrategy::tryFrom($strategy) : null)
            ?? throw new GatewayNotAvailable('The setting shop.tax.strategy (SHOP_TAX_STRATEGY) must be "none" or "gateway".');
    }

    private function fake(): FakeGateway
    {
        if ($this->app->environment('production')) {
            throw new GatewayNotAvailable(
                'The fake payment gateway cannot be used in production. Set the Stripe keys, or leave the shop off.',
            );
        }

        return $this->app->make(FakeGateway::class);
    }
}
