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
 */
final class RichText
{
    private static ?HtmlSanitizerInterface $sanitizer = null;

    public static function clean(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return self::sanitizer()->sanitize($html);
    }

    private static function sanitizer(): HtmlSanitizerInterface
    {
        return self::$sanitizer ??= new HtmlSanitizer(self::config());
    }

    private static function config(): HtmlSanitizerConfig
    {
        return (new HtmlSanitizerConfig)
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
            ->allowElement('img', ['src', 'alt', 'width', 'height'])
            // Links: http, https and mailto, plus relative URLs for internal pages.
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks()
            // Images: https or relative only (so no data: URLs and no mixed content).
            ->allowMediaSchemes(['https'])
            ->allowRelativeMedias()
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withAttributeSanitizer(new RichTextAttributeSanitizer);
    }
}
