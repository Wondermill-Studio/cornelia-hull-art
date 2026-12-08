<?php

namespace App\Shop;

use App\Enums\SettingKey;
use App\Models\Page;
use App\Site\PublicPresenter;
use App\Site\Views\LinkView;
use App\Support\ReservedPaths;
use App\Support\SiteSettings;
use Illuminate\Database\Eloquent\Collection;

/**
 * The shipping, returns and privacy pages: three of her own pages, named in
 * Site settings (plan section 3). Their words are hers and the owner's;
 * nothing here writes or supplies any.
 *
 * A policy is linked from the cart, the buyer's page and wherever else
 * only while the page it names is on the site at an address of its own. A
 * page that is not set, was taken off the site or moved to the trash is
 * simply not linked: nothing about it reaches a visitor.
 */
final class PolicyPages
{
    /** Setting => the words the link is known by in the studio. */
    public const KINDS = [
        'shipping' => SettingKey::ShippingPolicyPage,
        'returns' => SettingKey::ReturnsPolicyPage,
        'privacy' => SettingKey::PrivacyPolicyPage,
    ];

    public function __construct(private readonly SiteSettings $settings) {}

    /**
     * The pages that can be chosen: on the site, at an address of their own.
     *
     * @return Collection<int, Page>
     */
    public static function choices(): Collection
    {
        return Page::query()->published()->whereNotNull('slug')->orderBy('title')->orderBy('id')->get(['id', 'slug', 'title'])
            ->filter(fn (Page $page): bool => ReservedPaths::couldBePage((string) $page->slug))
            ->values();
    }

    /**
     * The policy pages that are set and on the site, by kind, in the order
     * shipping, returns, privacy.
     *
     * @return array<string, Page>
     */
    public function onSite(): array
    {
        $ids = [];

        foreach (self::KINDS as $kind => $key) {
            if (($id = $this->settings->policyPageId($key)) !== null) {
                $ids[$kind] = $id;
            }
        }

        if ($ids === []) {
            return [];
        }

        $pages = Page::query()->published()->whereKey(array_values($ids))->get(['id', 'slug', 'title'])->keyBy('id');
        $found = [];

        foreach ($ids as $kind => $id) {
            $page = $pages->get($id);

            if ($page !== null && ReservedPaths::couldBePage((string) $page->slug)) {
                $found[$kind] = $page;
            }
        }

        return $found;
    }

    /**
     * Links to them for a public page, under her own titles; a page named
     * for two policies is linked once.
     *
     * @return list<LinkView>
     */
    public function links(): array
    {
        $links = [];

        foreach ($this->onSite() as $page) {
            $links[$page->id] = new LinkView($page->title, PublicPresenter::pageHref((string) $page->slug));
        }

        return array_values($links);
    }

    /**
     * Which kinds have no page on the site: not chosen, or chosen and since
     * taken off the site.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        return array_values(array_diff(array_keys(self::KINDS), array_keys($this->onSite())));
    }
}
