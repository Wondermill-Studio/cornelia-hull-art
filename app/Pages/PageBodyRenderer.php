<?php

namespace App\Pages;

use App\Models\Page;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use App\Support\PictureNodes;
use App\Support\RichText;
use Closure;

/**
 * A page's main text as blocks to show, its pictures resolved to addresses
 * at the time of showing (work package 9). The stored text names each
 * picture by its photograph's number only (App\Support\PictureNodes); this
 * is the one place that turns a number into an address.
 *
 * - forSite(): for the public site, and the ONLY way public code shows a
 *   page's main text. Every address comes from PhotoPublisher::url(), so a
 *   picture is shown exactly when its photograph is public (the page on the
 *   site, the picture live, placed by the saved text, its sizes made). Any
 *   other picture is left out, as if it were not there.
 * - forStudio(): for the studio's "How it will look", through the studio's
 *   private routes; never a public address.
 *
 * Pure data, ready to send to the browser as it is:
 *
 *     [
 *         ['type' => 'text', 'html' => '<p>Cleaned HTML…</p>'],
 *         ['type' => 'picture', 'src' => '…/gallery.webp',
 *          'srcset' => '…/thumbnail.webp 480w, …/gallery.webp 1200w, …',
 *          'width' => 2400, 'height' => 1600, 'alt' => 'The stone…', 'caption' => null],
 *     ]
 *
 * A picture block names no record: the photograph's number stays on the
 * server, and the browser is given its addresses only.
 *
 * `html` was cleaned when it was saved (App\Casts\CleanRichText) and is
 * cleaned again here, with the column's own options, before it is shown as
 * it is (RichTextContent): text written past the model (a raw update, an
 * import, a restored backup) is made harmless too. Cleaning clean text
 * changes nothing.
 *
 * `width` and `height` are the largest size's, for the picture's shape:
 * shown no wider than that and no wider than the text, whole, never cropped. `caption` is always null for now: the
 * plan asks for none.
 *
 * In the browser: resources/js/components/rich-text/rich-text-blocks.tsx.
 */
final class PageBodyRenderer
{
    public function __construct(private readonly PhotoPublisher $publisher) {}

    /**
     * The page's main text as the public site shows it.
     *
     * @return list<array<string, mixed>>
     */
    public function forSite(Page $page): array
    {
        return $this->blocks($page, fn (Photograph $photo, string $size): ?string => $this->publisher->url($photo, $size));
    }

    /**
     * The page's main text as the studio shows it, pictures through the
     * studio's own routes (signed-in staff only).
     *
     * @return list<array<string, mixed>>
     */
    public function forStudio(Page $page): array
    {
        return $this->blocks($page, fn (Photograph $photo, string $size): string => route('studio.pages.photos.size', [
            'page' => $page->id,
            'photo' => $photo->id,
            'size' => $size,
        ]));
    }

    /**
     * @param  Closure(Photograph, string): ?string  $address
     * @return list<array<string, mixed>>
     */
    private function blocks(Page $page, Closure $address): array
    {
        // Cleaned as the column's cast cleans it (CleanRichText: no pictures
        // by address, own photographs only), so a picture of another record
        // goes with the cleaning. Removed ones are kept as numbers here only
        // so the text is split where they were; picture() leaves them out.
        $photos = Photograph::withTrashed()->of($page)->get()->keyBy('id');
        $body = RichText::clean($page->body, pictures: false, photos: array_values(array_map(intval(...), $photos->keys()->all())));
        $pieces = PictureNodes::split($body);
        $blocks = [];

        foreach ($pieces as $piece) {
            if (is_string($piece)) {
                $blocks[] = ['type' => 'text', 'html' => $piece];

                continue;
            }

            $photo = $photos->get($piece);
            $picture = $photo !== null ? $this->picture($photo, $address) : null;

            if ($picture !== null) {
                $blocks[] = $picture;
            }
        }

        return $blocks;
    }

    /**
     * @param  Closure(Photograph, string): ?string  $address
     * @return array<string, mixed>|null
     */
    private function picture(Photograph $photo, Closure $address): ?array
    {
        // Public or not is the publisher's to say (through $address).
        if ($photo->trashed() || ! $photo->hasSizes()) {
            return null;
        }

        /** @var array<string, array{width: int, height: int, bytes: int}> $sizes */
        $sizes = (array) $photo->sizes;
        $made = [];

        foreach ($sizes as $name => $size) {
            $url = $address($photo, (string) $name);

            if ($url !== null) {
                $made[(string) $name] = ['url' => $url, 'width' => (int) $size['width'], 'height' => (int) $size['height']];
            }
        }

        if ($made === []) {
            return null;
        }

        uasort($made, fn (array $a, array $b): int => $a['width'] <=> $b['width']);
        $largest = end($made);
        $srcset = [];

        // One address per width: a small photograph's sizes are all the same.
        foreach ($made as $size) {
            $srcset[$size['width']] ??= $size['url'].' '.$size['width'].'w';
        }

        return [
            'type' => 'picture',
            'src' => ($made['gallery'] ?? $largest)['url'],
            'srcset' => implode(', ', $srcset),
            'width' => $largest['width'],
            'height' => $largest['height'],
            'alt' => $photo->alt_text ?? '',
            'caption' => null,
        ];
    }
}
