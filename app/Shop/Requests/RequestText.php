<?php

namespace App\Shop\Requests;

use App\Inquiries\InquiryText;
use App\Shop\MadeToOrder\CustomerNotes;

/**
 * What a visitor types into a request form, as it is kept and checked:
 * the same plain text and the same refused patterns as a buyer's note on
 * a made-to-order piece (App\Shop\MadeToOrder\CustomerNotes, D-174), and
 * the same limit on web addresses as a Contact message (D-147). A request
 * is a longer thing than a note on a cart line, so its limits are its own.
 *
 * A refusal says only that the request cannot be taken as written. Which
 * pattern matched is never said, logged or kept. Passing is not
 * acceptance: Cornelia reads every request and may decline it.
 */
final class RequestText
{
    /** What a visitor may write with a request for a piece from a series. */
    public const SERIES_MESSAGE_MAX = 1500;

    /** "Tell Cornelia about it", on the commission form. */
    public const COMMISSION_MESSAGE_MAX = 3000;

    /** A short answer on the commission form (the subject, the occasion). */
    public const SHORT_MAX = 200;

    public const REFUSED = 'Cornelia cannot take this request as it is written. Please word it differently.';

    /** As it is kept, or null when there is nothing in it. */
    public static function tidy(mixed $text): ?string
    {
        return CustomerNotes::tidy($text);
    }

    /** One line: a short answer, with line ends made spaces. */
    public static function tidyLine(mixed $text): ?string
    {
        $text = CustomerNotes::tidy($text);

        return $text === null ? null : trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Why this text cannot be taken, as a sentence, or null when it can.
     * Give it the text as tidy() left it.
     */
    public static function problem(?string $text, int $max): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }

        if (mb_strlen($text) > $max) {
            return 'Please keep this to '.$max.' characters or fewer.';
        }

        if (InquiryText::links($text) > InquiryText::LINKS_MAX) {
            return 'Please include no more than '.InquiryText::LINKS_MAX.' web addresses.';
        }

        return CustomerNotes::matchesARefusedPattern($text) ? self::REFUSED : null;
    }
}
