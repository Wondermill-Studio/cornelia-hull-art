<?php

namespace App\Support;

use App\Enums\SettingKey;
use App\Models\Setting;
use Illuminate\Container\Attributes\Scoped;
use InvalidArgumentException;

/**
 * The site's owner-editable settings, over the `settings` table.
 *
 * Only the keys in SettingKey exist; asking for or writing any other key is an
 * error. A key with no stored value reads as its default. The table is read
 * once per request (the container shares one instance per request) and the
 * copy is refreshed whenever a value is written here.
 *
 * Themes::active() reads the theme from here; the default theme is named once,
 * in config/site.php.
 */
#[Scoped]
final class SiteSettings
{
    /** @var array<string, string|null>|null */
    private ?array $stored = null;

    public function get(SettingKey|string $key): ?string
    {
        $key = self::key($key);
        $stored = $this->load();

        return array_key_exists($key->value, $stored) ? $stored[$key->value] : $key->default();
    }

    /**
     * Store one value, checked and tidied by its key's rules.
     *
     * @throws InvalidArgumentException For an unknown key or an unacceptable value.
     */
    public function set(SettingKey|string $key, mixed $value): void
    {
        $this->setMany([self::key($key)->value => $value]);
    }

    /**
     * Store several values, all or none: every value is checked first.
     *
     * @param  array<string, mixed>  $values  Keyed by setting key.
     *
     * @throws InvalidArgumentException
     */
    public function setMany(array $values): void
    {
        $rows = [];

        foreach ($values as $key => $value) {
            $key = self::key($key);
            $rows[] = ['key' => $key->value, 'value' => json_encode($key->normalize($value), JSON_THROW_ON_ERROR)];
        }

        if ($rows === []) {
            return;
        }

        Setting::query()->upsert($rows, ['key'], ['value']);

        $this->stored = null;
    }

    public function theme(): string
    {
        return (string) $this->get(SettingKey::Theme);
    }

    /**
     * The theme for visitors whose browser asks for dark pages, or null when
     * they are shown the same as everyone (Themes::dark()).
     */
    public function darkTheme(): ?string
    {
        return $this->get(SettingKey::DarkTheme);
    }

    /**
     * The headline typed in Site settings, or null when there is none, in
     * which case the theme's own is used (Themes::homeHeadline()).
     */
    public function homeHeadline(): ?string
    {
        return $this->get(SettingKey::HomeHeadline);
    }

    public function homeText(): string
    {
        return (string) $this->get(SettingKey::HomeText);
    }

    public function contactEmail(): ?string
    {
        return $this->get(SettingKey::ContactEmail);
    }

    /**
     * Whether the shop is on. An order whose checkout has started is
     * honoured whatever this says afterwards: it has its own copy.
     */
    public function shopEnabled(): bool
    {
        return $this->get(SettingKey::ShopEnabled) === '1';
    }

    /**
     * Whether requests for an individual commission are taken: the
     * Commissions page and its form are on the site only then (D-172).
     * Apart from the shop: a request takes no payment.
     */
    public function commissionsEnabled(): bool
    {
        return $this->get(SettingKey::CommissionsEnabled) === '1';
    }

    /**
     * Whether made to order is offered at all (D-242). Off, no series is
     * public whatever is published: the list, each series' page and its
     * request form are "not found", the menu has no link and nothing from
     * a series can be put in a cart or checked out, exactly as when a
     * series is taken off the site (App\Site\PublicCatalog::seriesQuery()).
     * On with nothing public, the list says so to someone who arrives by
     * its address. An order or a quote that exists keeps its own copy and
     * is not touched by this.
     */
    public function madeToOrderEnabled(): bool
    {
        return $this->get(SettingKey::MadeToOrderEnabled) === '1';
    }

    /** The one flat shipping rate for an order, in whole cents (D-164). */
    public function shippingFlatCents(): int
    {
        return (int) $this->get(SettingKey::ShippingFlatCents);
    }

    /**
     * Which of her pages is the shipping, returns or privacy page: the
     * page's number, or null while none is chosen. Whether that page is on
     * the site is for whoever links to it to ask.
     */
    public function policyPageId(SettingKey $key): ?int
    {
        if (! in_array($key, [SettingKey::ShippingPolicyPage, SettingKey::ReturnsPolicyPage, SettingKey::PrivacyPolicyPage], true)) {
            throw new InvalidArgumentException("The setting [{$key->value}] is not a policy page.");
        }

        $id = $this->get($key);

        return $id === null ? null : (int) $id;
    }

    /**
     * Forget what was read, so the next read asks the database again.
     */
    public function flush(): void
    {
        $this->stored = null;
    }

    private static function key(SettingKey|string $key): SettingKey
    {
        return $key instanceof SettingKey
            ? $key
            : SettingKey::tryFrom($key) ?? throw new InvalidArgumentException("Unknown setting [{$key}].");
    }

    /**
     * @return array<string, string|null>
     */
    private function load(): array
    {
        if ($this->stored === null) {
            $this->stored = [];

            foreach (Setting::query()->get() as $row) {
                if (is_string($row->value) || $row->value === null) {
                    $this->stored[$row->key] = $row->value;
                }
            }
        }

        return $this->stored;
    }
}
