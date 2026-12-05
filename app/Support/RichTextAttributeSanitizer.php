<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Narrows attributes the stock sanitizer would otherwise pass through: link
 * targets (only _blank), image sizes (digits only) and scheme-relative URLs.
 */
final class RichTextAttributeSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedElements(): array
    {
        return ['a', 'img'];
    }

    public function getSupportedAttributes(): array
    {
        return ['href', 'src', 'target', 'width', 'height'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ($attribute === 'href' || $attribute === 'src') {
            // Scheme-relative URLs ("//host/x") are not caught by the relative-URL
            // check and would point at another site.
            return preg_match('#^[\\s/\\\\]{2}#', $value) === 1 ? null : $value;
        }

        if ($attribute === 'target') {
            return $value === '_blank' ? $value : null;
        }

        return preg_match('/^\d{1,5}$/', $value) === 1 ? $value : null;
    }
}
