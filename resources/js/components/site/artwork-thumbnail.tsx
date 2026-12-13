import { ArtworkImage } from '@/components/site/artwork-image';
import { maskStyle, resolveMask } from '@/lib/thumbnail/mask';
import type { MaskChoice, ThumbnailMask } from '@/lib/thumbnail/mask';
import { cn } from '@/lib/utils';
import type { ArtworkImageData } from '@/types';

/**
 * The picture that stands for a piece in a list, as the server sends it
 * (PublicPresenter::thumbnail()): her authored thumbnail, with the mask she
 * chose for it if any, or the piece's cover photograph, whole.
 */
export type ThumbnailData = ArtworkImageData & {
    /** The piece's own mask. Only an authored thumbnail has one. */
    mask?: ThumbnailMask | null;
    /** True of an authored thumbnail; absent of a cover photograph. */
    authored?: boolean;
};

type ArtworkThumbnailProps = {
    thumbnail: ThumbnailData;
    /**
     * The frame's proportions (`1`, `'4 / 3'`), when the place it is shown
     * in has a shape of its own. Without it the picture is shown at its
     * own proportions, as a list has always shown a cover.
     */
    aspect?: number | string;
    /**
     * Without `aspect`: `width` (default) fills the container's width,
     * never wider than the picture is; `contain` is as large as fits inside
     * a sized box. With `aspect`: `cover` (default) fills the frame and may
     * lose its edges; `contain` shows all of it inside the frame.
     */
    fit?: 'width' | 'contain' | 'cover';
    /** With `aspect`: which part stays in view (CSS `object-position`). */
    position?: string;
    /**
     * A mask of this place's own, or `false` for none. Left out, the
     * piece's own mask is used (lib/thumbnail/mask.ts).
     */
    mask?: MaskChoice;
    /** The `sizes` of the picture here; otherwise the thumbnail's own. */
    sizes?: string;
    /** Without `aspect`, with `fit="width"`: also no taller than this. */
    maxHeight?: string;
    loading?: 'lazy' | 'eager';
    draggable?: boolean;
    className?: string;
};

/** The frame's proportions as a number: `1`, `'4 / 3'`. */
function ratio(aspect: number | string): number {
    if (typeof aspect === 'number') {
        return aspect;
    }

    const [width, height = '1'] = aspect.split('/');

    return Number(width) / Number(height);
}

/**
 * Where the length of one entry of a `sizes` list begins: its last
 * top-level token (`332px`, `calc(...)`), after any media condition.
 */
function lengthStart(entry: string): number {
    let at = entry.length - 1;

    if (entry[at] === ')') {
        for (let depth = 0; at >= 0; at--) {
            depth += entry[at] === ')' ? 1 : entry[at] === '(' ? -1 : 0;

            if (depth === 0) {
                break;
            }
        }

        while (at > 0 && /[a-z-]/i.test(entry[at - 1])) {
            at--;
        }

        return at;
    }

    return entry.lastIndexOf(' ') + 1;
}

/**
 * `sizes` with every length multiplied by `by`. A picture covering a
 * frame narrower than its own proportions is drawn wider than the frame,
 * so the file chosen must be wider by as much to stay sharp.
 */
function widened(sizes: string, by: number): string {
    const entries: string[] = [];
    let depth = 0;
    let start = 0;

    for (let at = 0; at <= sizes.length; at++) {
        const character = sizes[at];
        depth += character === '(' ? 1 : character === ')' ? -1 : 0;

        if (at === sizes.length || (character === ',' && depth === 0)) {
            const entry = sizes.slice(start, at).trim();
            const from = lengthStart(entry);
            entries.push(
                `${entry.slice(0, from)}calc(${entry.slice(from)} * ${by.toFixed(3)})`,
            );
            start = at + 1;
        }
    }

    return entries.join(', ');
}

/**
 * A piece's thumbnail, or its cover when she has not made one: the one way
 * a list draws a piece's picture. The place that shows it says how (its
 * frame, how the picture fits, and its mask if it wants one or none); the
 * picture itself is the same file either way.
 */
export function ArtworkThumbnail({
    thumbnail,
    aspect,
    fit,
    position,
    mask,
    sizes,
    maxHeight,
    loading = 'lazy',
    draggable,
    className,
}: ArtworkThumbnailProps) {
    const clip = maskStyle(resolveMask(mask, thumbnail.mask));
    const image = sizes === undefined ? thumbnail : { ...thumbnail, sizes };

    if (aspect === undefined) {
        return (
            <ArtworkImage
                image={image}
                fit={fit === 'contain' ? 'contain' : 'width'}
                maxHeight={maxHeight}
                loading={loading}
                draggable={draggable}
                style={clip}
                className={className}
            />
        );
    }

    // Covering, a picture wider than its frame is drawn wider than the
    // frame, by as much as it is wider.
    const wider =
        fit === 'contain' ? 1 : image.width / image.height / ratio(aspect);
    const shown =
        wider > 1.001 && image.sizes && !/\bauto\b/.test(image.sizes)
            ? { ...image, sizes: widened(image.sizes, wider) }
            : image;

    return (
        <div
            data-thumbnail-frame=""
            className={cn('relative w-full overflow-hidden', className)}
            style={{ aspectRatio: String(aspect), ...clip }}
        >
            <img
                src={shown.src}
                srcSet={shown.srcSet}
                sizes={shown.sizes}
                width={shown.width}
                height={shown.height}
                alt={shown.alt}
                loading={loading}
                decoding="async"
                draggable={draggable}
                className={cn(
                    'absolute inset-0 size-full',
                    fit === 'contain' ? 'object-contain' : 'object-cover',
                )}
                style={position ? { objectPosition: position } : undefined}
            />
        </div>
    );
}
