<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Studio\ManageCollections;
use App\Actions\Studio\ManageSubjects;
use App\Actions\Studio\UpdateSiteSettings;
use App\Enums\SettingKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\UpdateSiteSettingsRequest;
use App\Models\Category;
use App\Models\Page;
use App\Models\Subject;
use App\Saving\ArtworkForm;
use App\Shop\PolicyPages;
use App\Shop\ShopReadiness;
use App\Support\SiteSettings;
use App\Support\Studio\CollectionCovers;
use App\Support\Theme;
use App\Support\Themes;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Site settings (work package 10): the theme, the home page words, the
 * contact email and the shop's settings (Phase 5: on or off, the flat
 * shipping rate, and which of her pages are the shipping, returns and
 * privacy pages), saved together with an explicit Save. The collections
 * and the subjects on the same screen are changed one at a time by
 * CollectionController and SubjectController.
 *
 * Nothing about payment accounts or keys is here: those are the owner's,
 * in Doppler (docs/secrets.md).
 */
class SiteSettingsController extends Controller
{
    public function show(Themes $themes, SiteSettings $settings, ShopReadiness $readiness, CollectionCovers $covers): Response
    {
        $collections = Category::query()->inOrder()->withCount('artworks')->get();
        $standing = $covers->of($collections);
        $active = $themes->active();
        $missing = $readiness->missingPoliciesNow();

        return Inertia::render('studio/site-settings', [
            'settings' => [
                // The theme the site shows now; always one of the registered ones.
                'theme' => $active->slug,
                // For devices set to dark; empty when they see the same.
                'darkTheme' => $themes->dark()->slug ?? '',
                'homeHeadline' => $settings->homeHeadline() ?? '',
                'homeText' => $settings->homeText(),
                'contactEmail' => $settings->contactEmail() ?? '',
            ],
            'shop' => [
                'enabled' => $settings->shopEnabled(),
                // In dollars, as she types it.
                'shippingRate' => ArtworkForm::dollars($settings->shippingFlatCents()),
                'shippingPage' => $settings->policyPageId(SettingKey::ShippingPolicyPage),
                'returnsPage' => $settings->policyPageId(SettingKey::ReturnsPolicyPage),
                'privacyPage' => $settings->policyPageId(SettingKey::PrivacyPolicyPage),
                'commissions' => $settings->commissionsEnabled(),
                'madeToOrder' => $settings->madeToOrderEnabled(),
            ],
            // Her pages that are on the site, to choose the policy pages from.
            'policyPages' => PolicyPages::choices()->map(fn (Page $page): array => ['id' => $page->id, 'title' => $page->title])->all(),
            // What stands in the way of the shop being on, as things are
            // saved now, and what is only worth pointing out.
            'shopChecks' => [
                'blocking' => $readiness->blocking($missing, $settings->contactEmail() !== null),
                'advice' => $readiness->advice($missing, $settings->contactEmail() !== null),
                'policiesRequired' => $readiness->requiresPolicies(),
            ],
            'themes' => array_values(array_map(fn (Theme $theme): array => [
                'slug' => $theme->slug,
                'name' => $theme->name,
                'description' => $theme->description,
                'scheme' => $theme->scheme,
                'headline' => $theme->headline,
                'background' => $theme->background,
                'picture' => $theme->assetUrl('hero.webp'),
            ], $themes->all())),
            // ?theme= and the sample home page are not served in production.
            'canPreview' => ! app()->isProduction(),
            'limits' => [
                'homeHeadline' => SettingKey::HomeHeadline->limit(),
                'homeText' => SettingKey::HomeText->limit(),
                'contactEmail' => SettingKey::ContactEmail->limit(),
                'subjectName' => ManageSubjects::NAME_MAX,
                'collectionName' => ManageCollections::NAME_MAX,
            ],
            // Each with whether the home page shows it and the piece that
            // stands for it there (D-305).
            'collections' => $collections->map(fn (Category $collection): array => [
                ...$this->collectionRow($collection),
                'onHomePage' => $collection->on_home_page,
                ...$standing[$collection->id],
            ])->values()->all(),
            'removedCollections' => Category::onlyTrashed()->orderBy('name')->orderBy('id')->withCount('artworks')->get()
                ->map($this->collectionRow(...))->values()->all(),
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

    /**
     * A collection as the screen lists it. `pieces` counts those not in the
     * trash, drafts and hidden ones included.
     *
     * @return array{id: int, name: string, singular: string, pieces: int}
     */
    private function collectionRow(Category $collection): array
    {
        return [
            'id' => $collection->id,
            'name' => $collection->name,
            'singular' => $collection->singular,
            'pieces' => (int) $collection->getAttribute('artworks_count'),
        ];
    }

    public function update(UpdateSiteSettingsRequest $request, UpdateSiteSettings $update): RedirectResponse
    {
        $update($request->settings());

        return to_route('studio.site-settings');
    }
}
