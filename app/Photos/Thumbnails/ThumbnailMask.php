<?php

namespace App\Photos\Thumbnails;

/**
 * The shapes a thumbnail can be shown through, and the one place that
 * knows them on the server (the page's counterpart is
 * resources/js/lib/thumbnail-mask.ts).
 *
 * A mask is a small description, `{"type": "ellipse"}`, stored with the
 * thumbnail's definition and sent to the page, which applies it when the
 * picture is shown: it is never cut into the file, so one unmasked file
 * serves the piece's own mask, another mask a page asks for, and none.
 *
 * Adding a shape (a stone's outline, say) is a new type here, with
 * whatever else describes it (`{"type": "path", "d": "…"}` in fractions
 * of the frame), and its drawing in thumbnail-mask.ts; nothing stored
 * changes and no file is made again.
 */
final class ThumbnailMask
{
    public const ELLIPSE = 'ellipse';

    /** @var list<string> */
    public const TYPES = [self::ELLIPSE];

    /**
     * The mask as it is stored and sent, or null for none (also for one
     * this version does not know).
     *
     * @return array{type: string}|null
     */
    public static function normalize(mixed $mask): ?array
    {
        if (! is_array($mask) || ! is_string($mask['type'] ?? null) || ! in_array($mask['type'], self::TYPES, true)) {
            return null;
        }

        return ['type' => $mask['type']];
    }
}
