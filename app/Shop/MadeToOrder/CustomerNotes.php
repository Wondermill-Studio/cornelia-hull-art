<?php

namespace App\Shop\MadeToOrder;

use Normalizer;

/**
 * A buyer's note on something made to order (plan section 9, D-174): how
 * it is kept, and the one check it passes wherever it is taken: when the
 * piece is put in a cart, when the note is changed in the cart, and again
 * when checkout starts, before anything is held or written
 * (App\Shop\Checkout\StartCheckout).
 *
 * - **Plain text.** tidy() keeps what she typed, with line ends as "\n",
 *   and takes out what cannot be seen and could mislead: control
 *   characters, and the invisible marks that reverse the direction of
 *   text. Emoji stay, with the joiners that hold one together. Nothing is
 *   read as markup, here or anywhere it is shown: every screen and email
 *   escapes it.
 * - **A limit** (MAX characters), refused with a sentence, never cut short
 *   without saying so.
 * - **Refused patterns** (`shop.notes.refused`): words and phrases for
 *   requests that are clearly not acceptable. Matched on whole words,
 *   whatever the capitals and accents, so a word that only contains one
 *   (a place, a surname) is not refused. A pattern ending in `*` matches
 *   every word that begins so.
 *
 * A refusal says only that the note cannot be taken as written (REFUSED).
 * Which pattern matched is never said to the visitor, written to a log or
 * kept anywhere, and neither is the note.
 *
 * **Passing this check is not acceptance.** Cornelia reads every note on
 * the order and may decline what she will not make. No outside service
 * sees a note.
 */
final class CustomerNotes
{
    /** The most characters of a note. */
    public const MAX = 500;

    public const REFUSED = 'Cornelia cannot take this request as it is written. Please word your note differently, or leave it out and write to her instead.';

    public const NOT_OFFERED = 'A note cannot be added to this one. Please take your note out to go on.';

    public static function tooLong(): string
    {
        return 'Please keep your note to '.self::MAX.' characters or fewer.';
    }

    /**
     * A note as it is kept, or null when there is nothing in it. Not cut
     * to length: problem() says when it is too long.
     */
    public static function tidy(mixed $note): ?string
    {
        if (! is_string($note) || ! mb_check_encoding($note, 'UTF-8')) {
            return null;
        }

        $note = str_replace(["\r\n", "\r"], "\n", $note);
        $note = str_replace("\t", ' ', $note);
        // Control characters but the line end; invisible format marks but
        // the two joiners emoji and some scripts need; private-use and
        // half characters.
        $note = (string) preg_replace('/[^\P{Cc}\n]+|[^\P{Cf}\x{200C}\x{200D}]+|[\p{Co}\p{Cs}]+/u', '', $note);
        // No more than one empty line at a time, and no spaces at line ends.
        $note = (string) preg_replace(['/[ \x{00A0}]+\n/u', '/\n{3,}/'], ["\n", "\n\n"], $note);
        $note = trim($note);

        return $note === '' ? null : $note;
    }

    /**
     * Why a note cannot be taken, as a sentence for the visitor, or null
     * when it can. Give it the note as tidy() left it.
     */
    public static function problem(?string $note): ?string
    {
        if ($note === null || $note === '') {
            return null;
        }

        if (mb_strlen($note) > self::MAX) {
            return self::tooLong();
        }

        return self::matchesARefusedPattern($note) ? self::REFUSED : null;
    }

    public static function matchesARefusedPattern(string $note): bool
    {
        $text = self::flatten($note);

        foreach (self::patterns() as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The configured words and phrases as expressions that match whole
     * words only.
     *
     * @return list<string>
     */
    private static function patterns(): array
    {
        $patterns = [];

        foreach ((array) config('shop.notes.refused', []) as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $entry = self::flatten($entry);
            $open = str_ends_with($entry, '*');
            $words = preg_split('/\s+/u', trim(rtrim($entry, '*')), -1, PREG_SPLIT_NO_EMPTY);

            if ($words === false || $words === []) {
                continue;
            }

            // Between the words of a phrase: any run of spaces or
            // punctuation, so "white-power" is "white power".
            $body = implode('[^\p{L}\p{N}]+', array_map(fn (string $word): string => preg_quote($word, '/'), $words));
            $patterns[] = '/(?<![\p{L}\p{N}])'.$body.($open ? '[\p{L}\p{N}]*' : '').'(?![\p{L}\p{N}])/u';
        }

        return $patterns;
    }

    /** Lower case, without accents, as both the note and the patterns are compared. */
    private static function flatten(string $text): string
    {
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_KD);
        $text = (string) preg_replace('/\p{Mn}+/u', '', $decomposed === false ? $text : $decomposed);

        return mb_strtolower($text);
    }
}
