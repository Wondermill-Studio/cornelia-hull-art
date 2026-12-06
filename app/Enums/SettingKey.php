<?php

namespace App\Enums;

use InvalidArgumentException;

/**
 * The site settings that exist, with their defaults and rules. Shipping and
 * shop keys arrive with the shop.
 */
enum SettingKey: string
{
    case Theme = 'theme';
    case HomeHeadline = 'home_headline';
    case HomeText = 'home_text';
    case ContactEmail = 'contact_email';

    /**
     * What the site uses until a value is stored. The home headline has none
     * of its own: until one is typed, each theme brings its own (see
     * config/site.php and Themes::homeHeadline()).
     */
    public function default(): ?string
    {
        return match ($this) {
            // One source of truth for the fallback theme.
            self::Theme => is_string($theme = config('site.default_theme')) ? $theme : 'misty-lake',
            self::HomeHeadline => null,
            self::HomeText => '',
            self::ContactEmail => null,
        };
    }

    /**
     * The most characters the value may have: the one limit the server
     * enforces and the screen shows.
     */
    public function limit(): int
    {
        return match ($this) {
            self::Theme => 100,
            // One line at the top of the home page, set very large.
            self::HomeHeadline => 100,
            // A short welcome: a few sentences.
            self::HomeText => 600,
            // The longest an email address may be.
            self::ContactEmail => 254,
        };
    }

    /**
     * Whether the value may be left empty (stored as nothing).
     */
    public function isOptional(): bool
    {
        return $this !== self::Theme;
    }

    /**
     * Check and tidy a value before it is stored. Words are plain text: tags
     * are removed, and the headline is one line.
     *
     * @throws InvalidArgumentException
     */
    public function normalize(mixed $value): ?string
    {
        if ($value === null) {
            return $this->isOptional() ? $this->empty() : throw new InvalidArgumentException("The setting [{$this->value}] cannot be empty.");
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The setting [{$this->value}] must be text.");
        }

        $value = match ($this) {
            self::HomeHeadline => trim((string) preg_replace('/\s+/u', ' ', strip_tags($value))),
            self::HomeText => trim(str_replace(["\r\n", "\r"], "\n", strip_tags($value))),
            default => trim($value),
        };

        if (mb_strlen($value) > $this->limit()) {
            throw new InvalidArgumentException("The setting [{$this->value}] is longer than {$this->limit()} characters.");
        }

        if ($value === '') {
            return $this->isOptional() ? $this->empty() : throw new InvalidArgumentException("The setting [{$this->value}] cannot be empty.");
        }

        if ($this === self::ContactEmail && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('The contact email is not a valid address.');
        }

        return $value;
    }

    /**
     * What an emptied optional value is stored as.
     */
    private function empty(): ?string
    {
        return $this === self::HomeText ? '' : null;
    }
}
