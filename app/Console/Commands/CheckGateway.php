<?php

namespace App\Console\Commands;

use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Gateways;
use App\Payments\Stripe\StripeClient;
use App\Payments\Stripe\StripeConfig;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * For whoever looks after the site: can this site reach its payment
 * provider, and is it set up as it should be? The first of the test-mode
 * checks of docs/stripe.md, and safe to run at any time.
 *
 * It only reads. With Stripe's keys set it makes two calls that change
 * nothing: it lists at most one payment page (which is also the one
 * permission the shop cannot do without) and reads the account's balance
 * only to learn which of Stripe's two modes answered; no amount is
 * printed. It prints no key, no secret, no address of a payment page and
 * nothing about a buyer.
 *
 * Exit code 0 only when everything it checked is as it should be.
 */
#[Signature('shop:check-gateway')]
#[Description('Check that the payment provider can be reached and is set up for this site (reads only; prints no secrets)')]
class CheckGateway extends Command
{
    /** How far the site's clock may differ from the provider's before it is called a fault, in seconds. */
    private const CLOCK_SECONDS = 60;

    /** How far before it is worth saying: a clock that is kept set by itself is within a second or two. */
    private const CLOCK_WARN_SECONDS = 10;

    public function handle(Gateways $gateways, Config $config): int
    {
        $name = $gateways->name();
        $this->line('Payment gateway in use: '.$name);
        $this->line('Environment: '.$this->laravel->environment());

        if ($name === Gateways::FAKE) {
            try {
                $gateways->current();
                $this->info('The fake gateway takes no money and needs no keys. There is nothing to reach.');

                return self::SUCCESS;
            } catch (GatewayNotAvailable $why) {
                $this->error($why->getMessage());

                return self::FAILURE;
            }
        }

        if ($name !== Gateways::STRIPE) {
            $this->error('SHOP_GATEWAY names a payment gateway that does not exist.');

            return self::FAILURE;
        }

        $this->warn('The Stripe gateway was written from Stripe\'s documentation and is UNVERIFIED until the checks of docs/stripe.md are done.');

        try {
            $stripe = StripeConfig::from($config, $this->laravel->environment('production'));
        } catch (GatewayNotAvailable $why) {
            $this->error('Not set up: '.$why->getMessage());

            return self::FAILURE;
        }

        $faults = 0;
        $this->line('Mode this site states: '.$stripe->mode.' (the key is a '.$stripe->mode.' key)');
        $this->line('Signing secrets for messages: '.count($stripe->webhookSecrets()).' set'.(count($stripe->webhookSecrets()) > 1 ? ' (one is the previous secret; remove it when the roll is over)' : ''));

        foreach ($stripe->webhookSecrets() as $secret) {
            if (! str_starts_with($secret, 'whsec_')) {
                $this->warn('A signing secret does not begin with whsec_, as Stripe\'s do. Check that it was copied from the endpoint\'s page.');
                $faults++;
            }
        }

        $this->line('API version sent with every call: '.StripeClient::API_VERSION);
        $this->line('Ways of paying asked for: '.implode(', ', $stripe->paymentMethods));
        $this->line('Time limits: '.$stripe->connectSeconds.' s to connect, '.$stripe->totalSeconds.' s in all');

        $client = new StripeClient($stripe);
        $began = microtime(true);
        $before = now()->getTimestamp();
        $pages = $client->get('/v1/checkout/sessions', [['limit', '1']]);
        $took = (int) round((microtime(true) - $began) * 1000);

        if ($pages->unanswered()) {
            $this->error('Stripe could not be reached from here (no answer within the time limits). Check outbound HTTPS to api.stripe.com.');

            return self::FAILURE;
        }

        $this->line('Reached Stripe in '.$took.' ms.');

        if (! $pages->ok() || ($pages->body['object'] ?? null) !== 'list') {
            $this->error('Stripe answered, and did not let the site list payment pages: '.$pages->describe());
            $this->line(match ($pages->status) {
                401 => 'The key was not accepted. Check STRIPE_SECRET in Doppler.',
                403 => 'The key may not read payment pages. A restricted key needs to read and write Checkout Sessions and to read PaymentIntents, Charges and Refunds.',
                default => 'See the request in Stripe\'s dashboard, by the request named above.',
            });

            return self::FAILURE;
        }

        $this->info('The key was accepted, and may read payment pages.');

        if ($pages->version !== null) {
            $this->line('API version Stripe answered with: '.$pages->version);

            if ($pages->version !== StripeClient::API_VERSION) {
                $this->warn('That is not the version the site asked for.');
                $faults++;
            }
        }

        if ($pages->serverTime !== null) {
            // Stripe's clock is in whole seconds and the call took time:
            // compared with the middle of the call.
            $skew = (int) round(($before + now()->getTimestamp()) / 2) - $pages->serverTime;
            $this->line('This site\'s clock against Stripe\'s: '.($skew === 0 ? 'the same second' : abs($skew).' s '.($skew > 0 ? 'ahead' : 'behind')));

            if (abs($skew) > self::CLOCK_SECONDS) {
                $this->error('The clocks differ by more than '.self::CLOCK_SECONDS.' s. Payment pages are asked to close at a set time and messages are refused when they seem too old: set the server\'s clock.');
                $faults++;
            } elseif (abs($skew) > self::CLOCK_WARN_SECONDS) {
                $this->warn('That is within what the site allows ('.self::CLOCK_SECONDS.' s), but more than a clock that is kept set should be out: check that the server keeps its clock set by itself (time synchronisation).');
            }
        } else {
            $this->warn('Stripe\'s clock could not be read from its answer, so the site\'s clock was not checked.');
        }

        $balance = $client->get('/v1/balance');
        $live = $balance->ok() ? ($balance->body['livemode'] ?? null) : null;

        if (is_bool($live)) {
            $answered = $live ? StripeConfig::LIVE : StripeConfig::TEST;
            $this->line('Mode Stripe answered in: '.$answered);

            if ($answered !== $stripe->mode) {
                $this->error('That is not the mode this site states. Do not take payments until this is understood.');
                $faults++;
            }
        } else {
            $this->warn('Stripe did not say which mode it answered in ('.$balance->describe().'). A restricted key may not be allowed to read the balance; the mode is then known only from how the key begins.');
        }

        $this->line('Address to give Stripe for its messages: '.rtrim((string) $config->get('app.url'), '/').'/payments/stripe/messages');
        $this->line('Whether Stripe can reach that address, and whether its messages arrive unchanged, is not something this command can see: docs/stripe.md, "Messages".');

        if ($faults > 0) {
            $this->error($faults.' thing'.($faults === 1 ? '' : 's').' to put right, above.');

            return self::FAILURE;
        }

        $this->info('Nothing wrong was found. This is not the verification of the Stripe gateway: that is the checklist in docs/stripe.md.');

        return self::SUCCESS;
    }
}
