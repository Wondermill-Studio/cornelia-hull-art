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

    return (
        <div
            data-thumbnail-frame=""
            className={cn('relative w-full overflow-hidden', className)}
            style={{ aspectRatio: String(aspect), ...clip }}
        >
            <img
                src={image.src}
                srcSet={image.srcSet}
                sizes={image.sizes}
                width={image.width}
                height={image.height}
                alt={image.alt}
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
