import type { CSSProperties } from 'react';

/*
 * The shapes a thumbnail can be shown through, and the one place on the
 * page that knows them (the server's counterpart is
 * App\Photos\Thumbnails\ThumbnailMask).
 *
 * A mask is a small description, `{ type: 'ellipse' }`, kept with the
 * piece's thumbnail and applied when the picture is drawn: the file itself
 * is never masked, so a page can show the same picture through the piece's
 * own mask, through another, or through none.
 *
 * To add a shape (a stone's outline, say): add its type to ThumbnailMask
 * and to App\Photos\Thumbnails\ThumbnailMask::TYPES, and an entry to
 * `shapes` saying how it clips a box of any size. `clipPath` is any CSS
 * clip-path whose coordinates are relative to the box (`ellipse()`,
 * `polygon()` in per cent, `shape()`, or `url(#id)` of an SVG clipPath with
 * `clipPathUnits="objectBoundingBox"`); `outline` is how the studio's
 * editor draws its edge over the photograph. Nothing else changes.
 */

export type ThumbnailMask = { type: 'ellipse' };

export type MaskType = ThumbnailMask['type'];

/**
 * What a component may say about the mask of the picture it draws:
 * a mask of its own, `false` for none whatever the piece says, or nothing,
 * which leaves it to the piece.
 */
export type MaskChoice = ThumbnailMask | false | null | undefined;

type Shape = {
    /** As the studio names it. */
    label: string;
    clipPath: string;
    /** The studio's outline of it inside the crop box. */
    outline: CSSProperties;
};

const shapes: Record<MaskType, Shape> = {
    ellipse: {
        label: 'Oval',
        clipPath: 'ellipse(50% 50% at 50% 50%)',
        outline: { borderRadius: '50%' },
    },
};

function known(mask: unknown): ThumbnailMask | null {
    if (
        typeof mask === 'object' &&
        mask !== null &&
        'type' in mask &&
        typeof mask.type === 'string' &&
        mask.type in shapes
    ) {
        return { type: mask.type as MaskType };
    }

    return null;
}

/**
 * Which mask a picture is drawn through:
 *   1. what the component asks for: a mask, or `false` for none;
 *   2. otherwise the piece's own;
 *   3. otherwise none.
 * A mask this version does not know counts as none.
 */
export function resolveMask(
    consumer: MaskChoice,
    own?: ThumbnailMask | null,
): ThumbnailMask | null {
    if (consumer === false) {
        return null;
    }

    return known(consumer) ?? known(own);
}

/** The style that clips a box to the mask; nothing for no mask. */
export function maskStyle(mask: ThumbnailMask | null): CSSProperties {
    return mask ? { clipPath: shapes[mask.type].clipPath } : {};
}

/** The studio's outline of the mask inside the crop box. */
export function maskOutline(mask: ThumbnailMask | null): CSSProperties | null {
    return mask ? shapes[mask.type].outline : null;
}

/** The masks the studio offers, with "none" first. */
export const maskOptions: { value: 'none' | MaskType; label: string }[] = [
    { value: 'none', label: 'No mask' },
    ...(Object.keys(shapes) as MaskType[]).map((type) => ({
        value: type,
        label: shapes[type].label,
    })),
];
