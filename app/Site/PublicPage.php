<?php

namespace App\Site;

use App\Models\Page;
use App\Site\Views\LinkView;
use App\Support\ReservedPaths;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Renders a public page with what every public page shares: the site's
 * name, its navigation and footer links, and the page's title and
 * description for the document head (resources/views/app.blade.php puts
 * them in the first response, so they are there without scripts).
 *
 * Navigation is Home and Gallery, then About and Contact when they are on
 * the site; the footer adds her other published pages. There is no sign-in
 * link on the public site.
 */
final class PublicPage
{
    public function __construct(private readonly PublicCatalog $catalog) {}

    public static function siteName(): string
    {
        $name = config('site.defaults.site_name');

        return is_string($name) && $name !== '' ? $name : 'Cornelia Hull';
    }

    /**
     * @param  array<string, mixed>  $props
     */
    public function render(string $component, string $title, ?string $description, array $props = []): Response
    {
        return Inertia::render($component, [
            ...$props,
            'site' => fn () => $this->chrome(),
            'meta' => [
                'title' => $title === '' ? self::siteName() : $title.' · '.self::siteName(),
                'description' => PublicPresenter::description($description),
            ],
        ]);
    }

    /**
     * @return array{name: string, nav: list<LinkView>, footer: list<LinkView>}
     */
    public function chrome(): array
    {
        $pages = $this->catalog->pages();
        $system = [];
        $others = [];

        foreach ($pages as $page) {
            // A page whose address belongs to the application is never linked.
            if (! ReservedPaths::couldBePage((string) $page->slug)) {
                continue;
            }

            $link = new LinkView($page->title, PublicPresenter::pageHref((string) $page->slug));

            if ($page->is_system && in_array($page->slug, ['about', 'contact'], true)) {
                $system[$page->slug] = $link;
            } else {
                $others[] = $link;
            }
        }

        $main = array_values(array_filter([
            new LinkView('Home', route('home', absolute: false)),
            new LinkView('Gallery', route('gallery', absolute: false)),
            $system['about'] ?? null,
            $system['contact'] ?? null,
        ]));

        return [
            'name' => self::siteName(),
            'nav' => $main,
            'footer' => [...array_slice($main, 1), ...$others],
        ];
    }

    /**
     * The About page, if it is on the site.
     */
    public function about(): ?Page
    {
        return $this->catalog->page('about');
    }
}
