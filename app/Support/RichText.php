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
     * @param  bool  $pictures  Whether `img` is kept. Off for text that has
     *                          no pictures yet (page bodies until the photo
     *                          pipeline; see Page::PICTURES_IN_BODY).
     */
    public static function clean(?string $html, bool $pictures = true): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return self::sanitizer($pictures)->sanitize($html);
    }

    private static function sanitizer(bool $pictures): HtmlSanitizerInterface
    {
        $key = $pictures ? 'pictures' : 'text';

        return self::$sanitizers[$key] ??= new HtmlSanitizer(self::config($pictures));
    }

    private static function config(bool $pictures): HtmlSanitizerConfig
    {
        $config = self::textConfig();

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
