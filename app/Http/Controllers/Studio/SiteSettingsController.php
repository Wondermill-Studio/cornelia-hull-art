<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Studio\ManageSubjects;
use App\Actions\Studio\UpdateSiteSettings;
use App\Enums\SettingKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\UpdateSiteSettingsRequest;
use App\Models\Subject;
use App\Support\SiteSettings;
use App\Support\Theme;
use App\Support\Themes;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Site settings (work package 10): the theme, the home page words and the
 * contact email, saved together with an explicit Save. The subjects on the
 * same screen are changed one at a time by SubjectController.
 *
 * No shop, shipping or payment settings are here; they arrive with the shop.
 */
class SiteSettingsController extends Controller
{
    public function show(Themes $themes, SiteSettings $settings): Response
    {
        $active = $themes->active();

        return Inertia::render('studio/site-settings', [
            'settings' => [
                // The theme the site shows now; always one of the registered ones.
                'theme' => $active->slug,
                'homeHeadline' => $settings->homeHeadline() ?? '',
                'homeText' => $settings->homeText(),
                'contactEmail' => $settings->contactEmail() ?? '',
            ],
            'themes' => array_values(array_map(fn (Theme $theme): array => [
                'slug' => $theme->slug,
                'name' => $theme->name,
                'description' => $theme->description,
                'scheme' => $theme->scheme,
                'headline' => $theme->headline,
                'background' => $theme->background,
                'picture' => $theme->assetUrl('hero.svg'),
            ], $themes->all())),
            // ?theme= and the sample home page are not served in production.
            'canPreview' => ! app()->isProduction(),
            'limits' => [
                'homeHeadline' => SettingKey::HomeHeadline->limit(),
                'homeText' => SettingKey::HomeText->limit(),
                'contactEmail' => SettingKey::ContactEmail->limit(),
                'subjectName' => ManageSubjects::NAME_MAX,
            ],
            'subjects' => Subject::query()->inOrder()->withCount('artworks')->get()
                ->map(fn (Subject $subject): array => [
                    'id' => $subject->id,
                    'name' => $subject->name,
                    'pieces' => (int) $subject->getAttribute('artworks_count'),
                ])->values()->all(),
            'removedSubjects' => Subject::onlyTrashed()->orderBy('name')->orderBy('id')->withCount('artworks')->get()
                ->map(fn (Subject $subject): array => [
                    'id' => $subject->id,
                    'name' => $subject->name,
                    'pieces' => (int) $subject->getAttribute('artworks_count'),
                ])->values()->all(),
        ]);
    }

    public function update(UpdateSiteSettingsRequest $request, UpdateSiteSettings $update): RedirectResponse
    {
        /** @var array{theme: string, home_headline?: string|null, home_text?: string|null, contact_email?: string|null} $validated */
        $validated = $request->validated();

        $update($validated);

        return to_route('studio.site-settings');
    }
}
