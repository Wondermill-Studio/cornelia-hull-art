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
     * What the site uses until a value is stored.
     */
    public function default(): ?string
    {
        return match ($this) {
            // One source of truth for the fallback theme.
            self::Theme => is_string($theme = config('site.default_theme')) ? $theme : 'misty-lake',
            self::HomeHeadline => 'Stillness, painted on stone',
            self::HomeText => '',
            self::ContactEmail => null,
        };
    }

    /**
     * Check and tidy a value before it is stored.
     *
     * @throws InvalidArgumentException
     */
    public function normalize(mixed $value): ?string
    {
        if ($value === null) {
            if ($this === self::ContactEmail) {
                return null;
            }

            throw new InvalidArgumentException("The setting [{$this->value}] cannot be empty.");
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The setting [{$this->value}] must be text.");
        }

        $value = trim($value);

        $limit = match ($this) {
            self::Theme => 100,
            self::HomeHeadline => 200,
            self::HomeText => 2000,
            self::ContactEmail => 254,
        };

        if (mb_strlen($value) > $limit) {
            throw new InvalidArgumentException("The setting [{$this->value}] is longer than {$limit} characters.");
        }

        return match ($this) {
            self::Theme, self::HomeHeadline => $value !== ''
                ? $value
                : throw new InvalidArgumentException("The setting [{$this->value}] cannot be empty."),
            self::HomeText => $value,
            self::ContactEmail => match (true) {
                $value === '' => null,
                filter_var($value, FILTER_VALIDATE_EMAIL) !== false => $value,
                default => throw new InvalidArgumentException('The contact email is not a valid address.'),
            },
        };
    }
}
