<?php

namespace App\Shop;

use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Gateways;
use Illuminate\Contracts\Foundation\Application;

/**
 * Whether the shop may be turned on (plan section 3, "the shop cannot be
 * turned on in production without the policy pages").
 *
 * The rule, checked whenever Site settings are saved with the shop on:
 *
 * 1. Everywhere: the site must be able to take payment. With no payment
 *    gateway to be had (no keys, no secret for checking the provider's
 *    messages, keys of the wrong kind for this site) a visitor could fill
 *    a cart and then be told the shop cannot take her money. What is
 *    missing is said after the sentence for her.
 * 2. In production: the shipping, returns and privacy pages must each be
 *    chosen and on the site. Anywhere else a missing one is only pointed
 *    out, so that the shop can be built and tried before their words
 *    exist.
 * 3. The site's contact email, the address the studio's own emails go
 *    to: without one nobody is emailed when an order is paid or a
 *    request arrives. In production the shop cannot be on without it;
 *    anywhere else that is pointed out.
 *
 * Turning the shop off is never refused. Nothing here looks again later:
 * a policy page taken off the site while the shop is on stops being
 * linked, and the settings screen says so (blocking()).
 */
final class ShopReadiness
{
    public const NO_GATEWAY = 'The site cannot take payments yet, so the shop cannot be turned on. The site’s owner needs to finish setting up payments first.';

    public const NO_CONTACT_EMAIL = 'The site has no contact email address, so nobody is emailed when an order is paid or a request arrives. Enter one under “Contact email” on this page.';

    public const NO_CONTACT_EMAIL_REFUSED = 'The site has no contact email address, so nobody would be emailed when an order is paid or a request arrives. Enter one under “Contact email” on this page. The shop cannot be turned on without it.';

    public const FOR_THE_OWNER = 'What is missing, for the person who looks after the site:';

    public function __construct(
        private readonly Application $app,
        private readonly Gateways $gateways,
        private readonly PolicyPages $policies,
    ) {}

    public function canTakePayment(): bool
    {
        return $this->whyNoPayment() === null;
    }

    /**
     * Why no payment can be taken, as GatewayNotAvailable has it: the
     * technical reason, naming settings (for the command line and the
     * log), and the same in plain words without a provider's or a
     * setting's name (for the screen). Null when payment can be taken.
     *
     * @return array{technical: string, plain: string|null}|null
     */
    public function whyNoPayment(): ?array
    {
        try {
            $this->gateways->current();
            $this->gateways->taxStrategy();
        } catch (GatewayNotAvailable $why) {
            return ['technical' => $why->getMessage(), 'plain' => $why->inPlainWords];
        }

        return null;
    }

    /** Whether the policy pages are required here, or only advised. */
    public function requiresPolicies(): bool
    {
        return $this->app->environment('production');
    }

    /**
     * Why the shop cannot be on, in sentences for her; empty when it can.
     *
     * @param  list<string>  $missingPolicies  Kinds with no page on the site (PolicyPages::missing()), as the settings will be.
     * @param  bool  $hasContactEmail  Whether the site has a contact email, as the settings will be.
     * @return list<string>
     */
    public function blocking(array $missingPolicies, bool $hasContactEmail = true): array
    {
        $reasons = [];

        $why = $this->whyNoPayment();

        if ($why !== null) {
            // First what it means for her; then, for whoever looks after
            // the site, what exactly is missing.
            $reasons[] = self::NO_GATEWAY.($why['plain'] !== null ? ' '.self::FOR_THE_OWNER.' '.$why['plain'] : '');
        }

        if ($this->requiresPolicies() && $missingPolicies !== []) {
            $reasons[] = self::policySentence($missingPolicies).' The shop cannot be turned on without '.(count($missingPolicies) === 1 ? 'it' : 'them').'.';
        }

        if ($this->requiresPolicies() && ! $hasContactEmail) {
            $reasons[] = self::NO_CONTACT_EMAIL_REFUSED;
        }

        return $reasons;
    }

    /**
     * What is worth pointing out without refusing; empty when nothing is.
     *
     * @param  list<string>  $missingPolicies
     * @param  bool  $hasContactEmail  Whether the site has a contact email.
     * @return list<string>
     */
    public function advice(array $missingPolicies, bool $hasContactEmail = true): array
    {
        if ($this->requiresPolicies()) {
            return [];
        }

        return [
            ...($missingPolicies === [] ? [] : [self::policySentence($missingPolicies).' Buyers are shown a link to each of these pages you choose; one that is not chosen is not linked.']),
            ...($hasContactEmail ? [] : [self::NO_CONTACT_EMAIL]),
        ];
    }

    /**
     * "There is no shipping page or privacy page chosen that is on your site."
     *
     * @param  list<string>  $missing
     */
    private static function policySentence(array $missing): string
    {
        $names = array_map(fn (string $kind): string => $kind.' page', $missing);
        $last = array_pop($names);
        $list = $names === [] ? $last : implode(', ', $names).' or '.$last;

        return 'There is no '.$list.' chosen that is on your site.';
    }

    /**
     * For the settings as they are stored now.
     *
     * @return list<string>
     */
    public function missingPoliciesNow(): array
    {
        return $this->policies->missing();
    }
}
