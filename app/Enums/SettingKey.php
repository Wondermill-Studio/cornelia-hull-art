<?php

namespace App\Enums;

use InvalidArgumentException;

/**
 * The site settings that exist, with their defaults and rules.
 *
 * Every value is stored as text. The shop's are: whether the shop is on
 * ("1" or "0"); the flat shipping rate for an order, in whole cents; and
 * which of her pages are the shipping, returns and privacy pages, each by
 * the page's number (a page keeps its number whatever its title or address
 * becomes) or nothing while none is chosen; and whether requests for an
 * individual commission are taken ("1" or "0"), which puts the
 * Commissions page and its form on the site; and whether made to order
 * is offered at all ("1" or "0"): off, the made-to-order pages leave the
 * site whatever series are published (App\Site\PublicCatalog).
 */
enum SettingKey: string
{
    case Theme = 'theme';
    case DarkTheme = 'dark_theme';
    case HomeHeadline = 'home_headline';
    case HomeText = 'home_text';
    case ContactEmail = 'contact_email';
    case ShopEnabled = 'shop_enabled';
    case ShippingFlatCents = 'shipping_flat_cents';
    case ShippingPolicyPage = 'shipping_policy_page';
    case ReturnsPolicyPage = 'returns_policy_page';
    case PrivacyPolicyPage = 'privacy_policy_page';
    case CommissionsEnabled = 'commissions_enabled';
    case MadeToOrderEnabled = 'made_to_order_enabled';

    /** The most the flat shipping rate may be: $9,999.99. */
    public const SHIPPING_MAX_CENTS = 999_999;

    /**
     * What the site uses until a value is stored. The home headline has none
     * of its own: until one is typed, each theme brings its own (see
     * config/site.php and Themes::homeHeadline()).
     */
    public function default(): ?string
    {
        return match ($this) {
            // One source of truth for the fallback theme.
            self::Theme => is_string($theme = config('site.default_theme')) ? $theme : 'morning-mist',
            // For a browser that asks for dark pages; stored as nothing when
            // every visitor is to see the same.
            self::DarkTheme => is_string($theme = config('site.default_dark_theme')) && $theme !== '' ? $theme : null,
            self::HomeHeadline => null,
            self::HomeText => '',
            self::ContactEmail => null,
            // Off until it is turned on; a rate of nothing until one is set
            // (config/site.php).
            self::ShopEnabled => config('site.defaults.shop_enabled') === true ? '1' : '0',
            self::ShippingFlatCents => (string) max(0, min(self::SHIPPING_MAX_CENTS, (int) config('site.defaults.shipping_flat_cents', 0))),
            self::ShippingPolicyPage, self::ReturnsPolicyPage, self::PrivacyPolicyPage => null,
            // Off until she turns it on.
            self::CommissionsEnabled => '0',
            // On until she turns it off: a site that had series on it
            // before this setting existed keeps showing them (D-242).
            self::MadeToOrderEnabled => '1',
        };
    }

    /**
     * The most characters the value may have: the one limit the server
     * enforces and the screen shows.
     */
    public function limit(): int
    {
        return match ($this) {
            self::Theme, self::DarkTheme => 100,
            // One line at the top of the home page, set very large.
            self::HomeHeadline => 100,
            // A short welcome: a few sentences.
            self::HomeText => 600,
            // The longest an email address may be.
            self::ContactEmail => 254,
            self::ShopEnabled, self::CommissionsEnabled, self::MadeToOrderEnabled => 1,
            self::ShippingFlatCents => strlen((string) self::SHIPPING_MAX_CENTS),
            // A page's number.
            self::ShippingPolicyPage, self::ReturnsPolicyPage, self::PrivacyPolicyPage => 20,
        };
    }

    /**
     * Whether the value may be left empty (stored as nothing).
     */
    public function isOptional(): bool
    {
        return ! in_array($this, [self::Theme, self::ShopEnabled, self::ShippingFlatCents, self::CommissionsEnabled, self::MadeToOrderEnabled], true);
    }

    /**
     * Check and tidy a value before it is stored. Words are plain text: tags
     * are removed, and the headline is one line.
     *
     * @throws InvalidArgumentException
     */
    public function normalize(mixed $value): ?string
    {
        if ($this->isOfTheShop()) {
            return $this->normalizeForTheShop($value);
        }

        if ($value === null) {
            return $this->isOptional() ? $this->empty() : throw new InvalidArgumentException("The setting [{$this->value}] cannot be empty.");
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The setting [{$this->value}] must be text.");
        }

        $value = match ($this) {
            self::HomeHeadline => trim((string) preg_replace('/\s+/u', ' ', strip_tags($value))),
            self::HomeText => trim(str_replace(["\r\n", "\r"], "\n", strip_tags($value))),
            default => trim($value),
        };

        if (mb_strlen($value) > $this->limit()) {
            throw new InvalidArgumentException("The setting [{$this->value}] is longer than {$this->limit()} characters.");
        }

        if ($value === '') {
            return $this->isOptional() ? $this->empty() : throw new InvalidArgumentException("The setting [{$this->value}] cannot be empty.");
        }

        if ($this === self::ContactEmail && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('The contact email is not a valid address.');
        }

        return $value;
    }

    private function isOfTheShop(): bool
    {
        return in_array($this, [
            self::ShopEnabled, self::ShippingFlatCents,
            self::ShippingPolicyPage, self::ReturnsPolicyPage, self::PrivacyPolicyPage,
            self::CommissionsEnabled, self::MadeToOrderEnabled,
        ], true);
    }

    /**
     * The shop's values are yes or no, an amount in whole cents, or a
     * page's number: given as that or as its text, stored as text.
     *
     * @throws InvalidArgumentException
     */
    private function normalizeForTheShop(mixed $value): ?string
    {
        if ($this === self::ShopEnabled || $this === self::CommissionsEnabled || $this === self::MadeToOrderEnabled) {
            return match (true) {
                $value === true, $value === 1, $value === '1' => '1',
                $value === false, $value === 0, $value === '0', $value === null, $value === '' => '0',
                default => throw new InvalidArgumentException(match ($this) {
                    self::ShopEnabled => 'The shop is either on or off.',
                    self::CommissionsEnabled => 'Commission requests are either taken or not.',
                    default => 'Made to order is either offered or not.',
                }),
            };
        }

        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return $this === self::ShippingFlatCents ? '0' : null;
        }

        if (is_string($value) && preg_match('/\A\d{1,18}\z/', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("The setting [{$this->value}] must be a whole number, zero or more.");
        }

        if ($this === self::ShippingFlatCents && $value > self::SHIPPING_MAX_CENTS) {
            throw new InvalidArgumentException('The shipping rate is larger than the shop allows.');
        }

        if ($this !== self::ShippingFlatCents && $value === 0) {
            throw new InvalidArgumentException("The setting [{$this->value}] must name a page.");
        }

        return (string) $value;
    }

    /**
     * What an emptied optional value is stored as.
     */
    private function empty(): ?string
    {
        return $this === self::HomeText ? '' : null;
    }
}
