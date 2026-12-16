<?php

namespace App\Http\Requests\Studio;

use App\Actions\Studio\UpdateSiteSettings;
use App\Enums\SettingKey;
use App\Saving\ArtworkForm;
use App\Shop\PolicyPages;
use App\Shop\ShopReadiness;
use App\Support\SiteSettings;
use App\Support\Themes;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What the Site settings screen sends: the theme, the home page words, the
 * contact email, and the shop's settings (on or off, the flat shipping
 * rate as she types it in dollars, and which of her pages are the
 * shipping, returns and privacy pages). The limits are SettingKey's, the
 * same ones the screen shows. The route's permission middleware decides
 * who may send it.
 *
 * The shop's settings may be left out, and are then left as they are.
 * Turning the shop on, or saving while it is on, is refused while
 * something it needs is missing (App\Shop\ShopReadiness).
 */
class UpdateSiteSettingsRequest extends FormRequest
{
    private const NOT_A_RATE = 'The shipping rate must be a number, such as 15 or 12.50.';

    private const NOT_A_PAGE = 'Choose one of your pages that is on the site, or none.';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $pages = Rule::in(self::choices());

        return [
            'theme' => ['required', 'string', Rule::in(array_keys(app(Themes::class)->all()))],
            // Left out: as it is. Empty: the same look for everyone.
            'dark_theme' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(app(Themes::class)->darkOnes()))],
            'home_headline' => ['nullable', 'string', 'max:'.SettingKey::HomeHeadline->limit()],
            'home_text' => ['nullable', 'string', 'max:'.SettingKey::HomeText->limit()],
            // The same check the store makes (filter_var), so they cannot disagree.
            'contact_email' => ['nullable', 'string', 'email:filter', 'max:'.SettingKey::ContactEmail->limit()],

            'shop_enabled' => ['sometimes', 'boolean', $this->shopCanBeOn(...)],
            'shipping_rate' => ['sometimes', 'nullable', 'string', 'max:20', $this->isRate(...)],
            'shipping_policy_page' => ['sometimes', 'nullable', 'integer', $pages],
            'returns_policy_page' => ['sometimes', 'nullable', 'integer', $pages],
            'privacy_policy_page' => ['sometimes', 'nullable', 'integer', $pages],
            'commissions_enabled' => ['sometimes', 'boolean'],
            'made_to_order_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'theme.required' => 'Choose one of the looks.',
            'theme.in' => 'Choose one of the looks.',
            'dark_theme.string' => 'Choose one of the dark looks, or the same look for everyone.',
            'dark_theme.in' => 'Choose one of the dark looks, or the same look for everyone.',
            'home_headline.max' => 'The headline can be up to :max characters.',
            'home_text.max' => 'The words under the headline can be up to :max characters.',
            'contact_email.email' => 'That doesn’t look like an email address. It should look like name@example.com.',
            'contact_email.max' => 'That email address is too long.',
            'shop_enabled.boolean' => 'The shop is either on or off.',
            'commissions_enabled.boolean' => 'Commission requests are either taken or not.',
            'made_to_order_enabled.boolean' => 'Made to order is either offered or not.',
            'shipping_rate.string' => self::NOT_A_RATE,
            'shipping_rate.max' => self::NOT_A_RATE,
            'shipping_policy_page.integer' => self::NOT_A_PAGE,
            'shipping_policy_page.in' => self::NOT_A_PAGE,
            'returns_policy_page.integer' => self::NOT_A_PAGE,
            'returns_policy_page.in' => self::NOT_A_PAGE,
            'privacy_policy_page.integer' => self::NOT_A_PAGE,
            'privacy_policy_page.in' => self::NOT_A_PAGE,
        ];
    }

    /**
     * What was sent, as UpdateSiteSettings takes it: the shipping rate in
     * whole cents, an empty one as nothing.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        if (array_key_exists('shipping_rate', $validated)) {
            $validated['shipping_flat_cents'] = ArtworkForm::cents($validated['shipping_rate']) ?? 0;
            unset($validated['shipping_rate']);
        }

        foreach (['shipping_policy_page', 'returns_policy_page', 'privacy_policy_page'] as $page) {
            if (array_key_exists($page, $validated) && $validated[$page] !== null) {
                $validated[$page] = (int) $validated[$page];
            }
        }

        return array_intersect_key($validated, array_flip(['theme', 'dark_theme', 'home_headline', 'home_text', 'contact_email', ...array_keys(UpdateSiteSettings::SHOP)]));
    }

    /**
     * The numbers of the pages that may be chosen as a policy page.
     *
     * @return list<int>
     */
    private static function choices(): array
    {
        return array_values(PolicyPages::choices()->pluck('id')->map(intval(...))->all());
    }

    /**
     * A rate as she may type it, read as a piece's price is
     * (App\Saving\ArtworkForm::cents): "15", "12.50", "$8". Empty is no
     * charge for shipping.
     */
    private function isRate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '' || (is_string($value) && trim($value) === '')) {
            return;
        }

        $cents = ArtworkForm::cents($value);

        if ($cents === null) {
            $fail(is_string($value) && preg_match('/^\s*\$?\s*\d+,\d{1,2}\s*$/', $value) === 1 ? 'Use a point before the cents, such as 12.50.' : self::NOT_A_RATE);

            return;
        }

        if ($cents > SettingKey::SHIPPING_MAX_CENTS) {
            $fail('The shipping rate must be '.number_format(SettingKey::SHIPPING_MAX_CENTS / 100, 2).' or less.');
        }
    }

    /**
     * On only while nothing it needs is missing, with the policy pages as
     * this save will leave them.
     */
    private function shopCanBeOn(string $attribute, mixed $value, Closure $fail): void
    {
        if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $choices = self::choices();
        $settings = app(SiteSettings::class);
        $missing = [];

        foreach (PolicyPages::KINDS as $kind => $key) {
            $id = $this->has($key->value) ? $this->input($key->value) : $settings->policyPageId($key);

            if (! is_numeric($id) || ! in_array((int) $id, $choices, true)) {
                $missing[] = $kind;
            }
        }

        $email = $this->has('contact_email') ? $this->input('contact_email') : $settings->contactEmail();

        $reasons = app(ShopReadiness::class)->blocking($missing, is_string($email) && trim($email) !== '');

        if ($reasons !== []) {
            $fail(implode(' ', $reasons));
        }
    }
}
