<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Sanitizes HTML produced by the admin rich-text editor.
 *
 * Always call RichText::clean() before saving editor content, so that stored
 * HTML is safe to render with dangerouslySetInnerHTML (see RichTextContent).
 * The allow-list matches exactly what the editor can produce; everything else
 * (scripts, styles, iframes, event handlers, unknown attributes) is removed.
 *
 * It never shortens text. (The sanitizer's own default cuts input longer than
 * 20,000 bytes without a word, which lost the end of long text and hid it
 * from RichTextMaxLength.) Limit the size of what is sent with validation,
 * before it gets here: RichTextMaxLength for what a reader sees, and a cap on
 * the raw markup (see App\Saving\PageForm).
 */
final class RichText
{
    /** @var array<string, HtmlSanitizerInterface> */
    private static array $sanitizers = [];

    /**
     * @param  bool  $pictures  Whether `img` is kept (pictures by address,
     *                          for text that has no photographs of its own).
     * @param  list<int>|null  $photos  Pictures placed by photograph number
     *                                  (PictureNodes): the numbers this text
     *                                  may place; any other is removed. Null:
     *                                  none are kept (the default).
     */
    public static function clean(?string $html, bool $pictures = true, ?array $photos = null): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        if ($photos === null) {
            return self::sanitizer($pictures, false)->sanitize($html);
        }

        return PictureNodes::keep(self::sanitizer($pictures, true)->sanitize($html), $photos);
    }

    /**
     * The photographs a text asks to place (PictureNodes), read the way
     * clean() reads them, before deciding whether it may.
     *
     * @return list<int>
     */
    public static function photoIds(?string $html): array
    {
        if ($html === null || ! str_contains(strtolower($html), '<figure')) {
            return [];
        }

        return PictureNodes::ids(PictureNodes::keep(self::sanitizer(false, true)->sanitize($html), null));
    }

    private static function sanitizer(bool $pictures, bool $photos): HtmlSanitizerInterface
    {
        $key = ($pictures ? 'pictures' : 'text').($photos ? '+photos' : '');

        return self::$sanitizers[$key] ??= new HtmlSanitizer(self::config($pictures, $photos));
    }

    private static function config(bool $pictures, bool $photos): HtmlSanitizerConfig
    {
        $config = self::textConfig();

        if ($photos) {
            // Only the photograph's number; PictureNodes::keep() checks the
            // rest (one empty figure, at the top level, of an allowed number).
            $config = $config->allowElement('figure', ['data-photo']);
        }

        return $pictures
            ? $config
                ->allowElement('img', ['src', 'alt', 'width', 'height'])
                // Images: https or relative only (so no data: URLs and no mixed content).
                ->allowMediaSchemes(['https'])
                ->allowRelativeMedias()
            : $config;
    }

    private static function textConfig(): HtmlSanitizerConfig
    {
        return (new HtmlSanitizerConfig)
            // Never cut: see the class comment.
            ->withMaxInputLength(-1)
            // Unwrapped (text kept) rather than dropped with their content.
            ->blockElement('div')
            ->blockElement('span')
            ->allowElement('p')
            ->allowElement('br')
            ->allowElement('h2')
            ->allowElement('h3')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('ul')
            ->allowElement('ol')
            ->allowElement('li')
            ->allowElement('blockquote')
            ->allowElement('a', ['href', 'target', 'rel'])
            // Links: http, https and mailto, plus relative URLs for internal pages.
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks()
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withAttributeSanitizer(new RichTextAttributeSanitizer);
    }
}
