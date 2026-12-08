<?php

namespace App\Rules;

use App\Support\RichText;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Limits rich text by the characters a reader sees, not by the markup.
 *
 * The value is cleaned first (so anything the sanitizer would remove does not
 * count), tags are dropped and entities decoded ("&amp;" is one character).
 * The browser editor's counter is a convenience; this is the real limit.
 */
final class RichTextMaxLength implements ValidationRule
{
    /**
     * @param  string|null  $message  In her words; `:max` becomes the limit, written with thousands separators.
     */
    public function __construct(private readonly int $max, private readonly ?string $message = null) {}

    public static function plainTextLength(?string $html): int
    {
        $text = html_entity_decode(strip_tags(RichText::clean($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strlen(trim($text));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail('The :attribute must be text.');

            return;
        }

        if (self::plainTextLength($value) > $this->max) {
            $fail($this->message !== null
                ? str_replace(':max', number_format($this->max), $this->message)
                : "The :attribute must not be longer than {$this->max} characters.");
        }
    }
}
