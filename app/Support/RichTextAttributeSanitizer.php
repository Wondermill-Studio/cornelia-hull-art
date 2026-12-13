<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Narrows attributes the stock sanitizer would otherwise pass through: link
 * targets (only _blank), image sizes (digits only), scheme-relative URLs and
 * a placed picture's photograph number (digits only; App\Support\PictureNodes).
 */
final class RichTextAttributeSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedElements(): array
    {
        return ['a', 'img', 'figure'];
    }

    public function getSupportedAttributes(): array
    {
        return ['href', 'src', 'target', 'width', 'height', 'data-photo'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ($attribute === 'href' || $attribute === 'src') {
            // Scheme-relative URLs ("//host/x") are not caught by the relative-URL
            // check and would point at another site.
            return preg_match('#^[\\s/\\\\]{2}#', $value) === 1 ? null : $value;
        }

        if ($attribute === 'data-photo') {
            // A photograph's number and nothing else: never an address.
            return preg_match('/^[1-9][0-9]{0,9}$/', $value) === 1 ? $value : null;
        }

        if ($attribute === 'target') {
            return $value === '_blank' ? $value : null;
        }

        return preg_match('/^\d{1,5}$/', $value) === 1 ? $value : null;
    }
}
