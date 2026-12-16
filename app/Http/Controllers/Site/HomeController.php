<?php

namespace App\Http\Controllers\Site;

use App\Enums\PhotoFace;
use App\Http\Controllers\Controller;
use App\Models\Artwork;
use App\Models\Page;
use App\Site\GalleryFilters;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Support\SiteSettings;
use App\Support\Themes;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * The home page: the hero with her headline, the featured pieces, the
 * collections with their counts, "Turn it over", and the About teaser.
 * A section with nothing to show is left out (null), so a new site with no
 * public pieces shows the hero and the footer only.
 */
final class HomeController extends Controller
{
    public function __invoke(
        Request $request,
        PublicCatalog $catalog,
        PublicPresenter $presenter,
        PublicPage $page,
        Themes $themes,
        SiteSettings $settings,
    ): Response {
        $theme = $themes->forRequest($request);
        $text = trim($settings->homeText());
        $tagline = config('site.defaults.tagline');
        $about = $page->about();
        // Read once: the featured section and the picture for link
        // previews (PublicPage::shareImage) both use them.
        $featured = $catalog->featured();

        return $page->render('site/home', '', $text !== '' ? $text : $themes->homeHeadline($theme), [
            'hero' => [
                'eyebrow' => is_string($tagline) && $tagline !== '' ? $tagline : null,
                'headline' => $themes->homeHeadline($theme),
                'text' => $text !== '' ? $text : null,
                'galleryHref' => route('gallery', absolute: false),
            ],
            'featured' => fn () => $this->featured($featured, $presenter),
            'collections' => fn () => $this->collections($catalog, $presenter),
            'turnItOver' => fn () => $this->turnItOver($catalog, $presenter),
            'about' => fn () => $about !== null ? $this->about($about, $catalog) : null,
        ], canonical: route('home', absolute: false), piece: $featured->first());
    }

    /**
     * The featured pieces, of which the page shows one at a time. Each is
     * a card (`image` is her authored thumbnail when she made one, for the
     * small picture a visitor chooses the piece by) with `picture`, the
     * piece's cover photograph, whole: the one shown large.
     *
     * @param  Collection<int, Artwork>  $pieces  PublicCatalog::featured()
     * @return array{pieces: list<array<string, mixed>>}|null
     */
    private function featured(Collection $pieces, PublicPresenter $presenter): ?array
    {
        $covers = [];

        foreach ($pieces as $piece) {
            $covers[(string) $piece->slug] = $presenter->cover($piece);
        }

        $cards = $presenter->cards($pieces);

        if ($cards === []) {
            return null;
        }

        return [
            'pieces' => array_map(fn ($card) => [
                ...$card->toArray(),
                'picture' => ($covers[$card->slug] ?? $card->image)->toArray(),
            ], $cards),
        ];
    }

    /**
     * The collections she shows here that have public pieces, each with its
     * count and the picture of its cover: the piece she chose, or the
     * collection's first (PublicCatalog::homeCollections()).
     *
     * @return list<array<string, mixed>>
     */
    private function collections(PublicCatalog $catalog, PublicPresenter $presenter): array
    {
        $collections = [];

        foreach ($catalog->homeCollections() as ['collection' => $collection, 'count' => $count, 'cover' => $cover]) {
            $image = $cover !== null ? $presenter->thumbnail($cover) : null;

            $collections[] = array_filter([
                'name' => $collection->name,
                'href' => GalleryFilters::href($collection->slug, null),
                'count' => $count,
                'image' => $image?->decorative()->toArray(),
            ], fn ($value) => $value !== null);
        }

        return $collections;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function turnItOver(PublicCatalog $catalog, PublicPresenter $presenter): ?array
    {
        $piece = $catalog->turnItOver();

        if ($piece === null || $piece->slug === null) {
            return null;
        }

        $faces = $presenter->faces($piece);

        if ($faces === null) {
            return null;
        }

        // The two faces are named by the site, "Front" and "Reverse": they
        // are the names of a choice, not captions. Which photograph is
        // which she chose in the studio (D-297); her working labels play
        // no part and are never sent (D-241).
        return array_filter([
            'title' => $piece->title,
            'href' => PublicPresenter::pieceHref($piece->slug),
            'summary' => self::summaryOf($piece),
            'front' => [...$faces['front']['image']->toArray(), 'label' => PhotoFace::Front->label(), 'href' => $faces['front']['href']],
            'reverse' => [...$faces['reverse']['image']->toArray(), 'label' => PhotoFace::Reverse->label(), 'href' => $faces['reverse']['href']],
        ], fn ($value) => $value !== null);
    }

    /**
     * The About teaser: her introduction as the quote, the first paragraph
     * of the page as the text. Left out when the page has no words.
     *
     * @return array<string, mixed>|null
     */
    private function about(Page $about, PublicCatalog $catalog): ?array
    {
        $quote = trim((string) $about->intro);
        $text = self::firstParagraph($about->body);

        if ($quote === '' && $text === null) {
            return null;
        }

        $contact = $catalog->page('contact');

        return array_filter([
            'title' => $about->title,
            'quote' => $quote !== '' ? $quote : null,
            'text' => $text,
            'href' => PublicPresenter::pageHref('about'),
            'contactHref' => $contact !== null ? route('contact', absolute: false) : null,
        ], fn ($value) => $value !== null);
    }

    private static function summaryOf(Artwork $piece): ?string
    {
        $summary = trim((string) $piece->summary);

        return $summary !== '' ? $summary : null;
    }

    /**
     * The first paragraph of stored rich text, as plain text, at most about
     * 320 characters.
     */
    private static function firstParagraph(?string $html): ?string
    {
        $html = (string) $html;
        $first = preg_match('#<p[^>]*>(.*?)</p>#is', $html, $match) === 1 ? $match[1] : $html;
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $first)), ENT_QUOTES | ENT_HTML5)));

        if ($text === '') {
            return null;
        }

        return mb_strlen($text) <= 320 ? $text : rtrim(mb_substr($text, 0, 317)).'…';
    }
}
