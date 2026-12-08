<?php

namespace App\Actions\Studio;

use App\Enums\ActivityAction;
use App\Enums\SettingKey;
use App\Support\ActivityRecorder;
use App\Support\SiteSettings;
use App\Support\Themes;
use Illuminate\Support\Facades\DB;

/**
 * Saves the Site settings screen's four values together and writes one line in
 * the activity log saying WHAT changed. The line names the settings, and for
 * the theme the two names. It never holds the words typed or the email
 * address; nothing is written if nothing changed.
 */
final class UpdateSiteSettings
{
    public function __construct(private readonly SiteSettings $settings, private readonly Themes $themes) {}

    /**
     * @param  array{theme: string, home_headline?: string|null, home_text?: string|null, contact_email?: string|null}  $input  Already validated.
     * @return list<string> What changed, as in the activity log; empty when nothing did.
     */
    public function __invoke(array $input): array
    {
        $new = [
            SettingKey::Theme->value => SettingKey::Theme->normalize($input['theme']),
            SettingKey::HomeHeadline->value => SettingKey::HomeHeadline->normalize($input['home_headline'] ?? null),
            SettingKey::HomeText->value => SettingKey::HomeText->normalize($input['home_text'] ?? null),
            SettingKey::ContactEmail->value => SettingKey::ContactEmail->normalize($input['contact_email'] ?? null),
        ];

        $old = [
            SettingKey::Theme->value => $this->settings->theme(),
            SettingKey::HomeHeadline->value => $this->settings->homeHeadline(),
            SettingKey::HomeText->value => $this->settings->homeText(),
            SettingKey::ContactEmail->value => $this->settings->contactEmail(),
        ];

        $changes = [];

        if ($old['theme'] !== $new['theme']) {
            $changes[] = 'Theme: '.$this->themeName((string) $old['theme']).' to '.$this->themeName((string) $new['theme']);
        }

        foreach ([
            SettingKey::HomeHeadline->value => 'Home headline changed',
            SettingKey::HomeText->value => 'Home text changed',
            SettingKey::ContactEmail->value => 'Contact email changed',
        ] as $key => $words) {
            if ($old[$key] !== $new[$key]) {
                $changes[] = $words;
            }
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
