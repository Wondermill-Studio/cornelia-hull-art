<?php

namespace App\Actions\Studio;

use App\Enums\ActivityAction;
use App\Enums\SettingKey;
use App\Shop\Money;
use App\Support\ActivityRecorder;
use App\Support\SiteSettings;
use App\Support\Themes;
use Illuminate\Support\Facades\DB;

/**
 * Saves the Site settings screen's values together and writes one line in
 * the activity log saying WHAT changed. The line names the settings; for
 * the theme the two names, for the shop whether it was turned on or off,
 * and for the shipping rate the two amounts. It never holds the words
 * typed or the email address; nothing is written if nothing changed.
 *
 * The shop's settings (whether it is on, the flat shipping rate, the three
 * policy pages, whether commission requests are taken, whether made to order is offered) are saved only when they are sent: a save that leaves
 * them out leaves them as they are.
 */
final class UpdateSiteSettings
{
    /** The shop's settings, by the name the screen sends each under. */
    public const SHOP = [
        'shop_enabled' => SettingKey::ShopEnabled,
        'shipping_flat_cents' => SettingKey::ShippingFlatCents,
        'shipping_policy_page' => SettingKey::ShippingPolicyPage,
        'returns_policy_page' => SettingKey::ReturnsPolicyPage,
        'privacy_policy_page' => SettingKey::PrivacyPolicyPage,
        'commissions_enabled' => SettingKey::CommissionsEnabled,
        'made_to_order_enabled' => SettingKey::MadeToOrderEnabled,
    ];

    public function __construct(private readonly SiteSettings $settings, private readonly Themes $themes) {}

    /**
     * @param  array<string, mixed>  $input  Already validated: theme, home_headline, home_text, contact_email, and any of dark_theme and the shop's (self::SHOP), the shipping rate in whole cents.
     * @return list<string> What changed, as in the activity log; empty when nothing did.
     */
    public function __invoke(array $input): array
    {
        /** @var array<string, mixed> $new */
        $new = [
            SettingKey::Theme->value => SettingKey::Theme->normalize($input['theme']),
            SettingKey::HomeHeadline->value => SettingKey::HomeHeadline->normalize($input['home_headline'] ?? null),
            SettingKey::HomeText->value => SettingKey::HomeText->normalize($input['home_text'] ?? null),
            SettingKey::ContactEmail->value => SettingKey::ContactEmail->normalize($input['contact_email'] ?? null),
        ];

        /** @var array<string, mixed> $old */
        $old = [
            SettingKey::Theme->value => $this->settings->theme(),
            SettingKey::HomeHeadline->value => $this->settings->homeHeadline(),
            SettingKey::HomeText->value => $this->settings->homeText(),
            SettingKey::ContactEmail->value => $this->settings->contactEmail(),
        ];

        if (array_key_exists('dark_theme', $input)) {
            $new[SettingKey::DarkTheme->value] = SettingKey::DarkTheme->normalize($input['dark_theme']);
            $old[SettingKey::DarkTheme->value] = $this->settings->darkTheme();
        }

        foreach (self::SHOP as $name => $key) {
            if (array_key_exists($name, $input)) {
                $new[$key->value] = $key->normalize($input[$name]);
                $old[$key->value] = $this->settings->get($key);
            }
        }

        $changes = [];

        if ($old['theme'] !== $new['theme']) {
            $changes[] = 'Theme: '.$this->themeName((string) $old['theme']).' to '.$this->themeName((string) $new['theme']);
        }

        $dark = SettingKey::DarkTheme->value;

        if (array_key_exists($dark, $new) && $old[$dark] !== $new[$dark]) {
            $changes[] = $new[$dark] === null ? 'Look for dark devices: the same as everyone' : 'Look for dark devices: '.$this->themeName((string) $new[$dark]);
        }

        foreach ([
            SettingKey::HomeHeadline->value => 'Home headline changed',
            SettingKey::HomeText->value => 'Home text changed',
            SettingKey::ContactEmail->value => 'Contact email changed',
            SettingKey::ShippingPolicyPage->value => 'Shipping page changed',
            SettingKey::ReturnsPolicyPage->value => 'Returns page changed',
            SettingKey::PrivacyPolicyPage->value => 'Privacy page changed',
        ] as $key => $words) {
            if (array_key_exists($key, $new) && $old[$key] !== $new[$key]) {
                $changes[] = $words;
            }
        }

        $shop = SettingKey::ShopEnabled->value;

        if (array_key_exists($shop, $new) && $old[$shop] !== $new[$shop]) {
            $changes[] = $new[$shop] === '1' ? 'Shop turned on' : 'Shop turned off';
        }

        $commissions = SettingKey::CommissionsEnabled->value;

        if (array_key_exists($commissions, $new) && $old[$commissions] !== $new[$commissions]) {
            $changes[] = $new[$commissions] === '1' ? 'Commission requests turned on' : 'Commission requests turned off';
        }

        $made = SettingKey::MadeToOrderEnabled->value;

        if (array_key_exists($made, $new) && $old[$made] !== $new[$made]) {
            $changes[] = $new[$made] === '1' ? 'Made to order turned on' : 'Made to order turned off';
        }

        $shipping = SettingKey::ShippingFlatCents->value;

        if (array_key_exists($shipping, $new) && $old[$shipping] !== $new[$shipping]) {
            $changes[] = 'Shipping rate: '.Money::cents(is_numeric($old[$shipping]) ? (int) $old[$shipping] : 0)->formatExact().' to '.Money::cents(is_numeric($new[$shipping]) ? (int) $new[$shipping] : 0)->formatExact();
        }

        if ($changes === []) {
            return [];
        }

        DB::transaction(function () use ($new, $changes): void {
            $this->settings->setMany($new);
            ActivityRecorder::record(ActivityAction::SettingsChanged, null, implode('; ', $changes));
        });

        return $changes;
    }

    private function themeName(string $slug): string
    {
        return $this->themes->find($slug)->name ?? $slug;
    }
}
