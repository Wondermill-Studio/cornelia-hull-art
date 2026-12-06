<?php

namespace App\Http\Requests\Studio;

use App\Enums\SettingKey;
use App\Support\Themes;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What the Site settings screen sends: the theme, the home page words and the
 * contact email. The limits are SettingKey's, the same ones the screen shows.
 * The route's permission middleware decides who may send it.
 */
class UpdateSiteSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'theme' => ['required', 'string', Rule::in(array_keys(app(Themes::class)->all()))],
            'home_headline' => ['nullable', 'string', 'max:'.SettingKey::HomeHeadline->limit()],
            'home_text' => ['nullable', 'string', 'max:'.SettingKey::HomeText->limit()],
            // The same check the store makes (filter_var), so they cannot disagree.
            'contact_email' => ['nullable', 'string', 'email:filter', 'max:'.SettingKey::ContactEmail->limit()],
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
            'home_headline.max' => 'The headline can be up to :max characters.',
            'home_text.max' => 'The words under the headline can be up to :max characters.',
            'contact_email.email' => 'That doesn\'t look like an email address. It should look like name@example.com.',
            'contact_email.max' => 'That email address is too long.',
        ];
    }
}
