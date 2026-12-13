import type { CSSProperties } from 'react';
import { cn } from '@/lib/utils';
import type { ArtworkImageData } from '@/types';

type ArtworkImageProps = {
    image: ArtworkImageData;
    /**
     * `width` (default): fill the container's width, height follows, but
     * never wider than the image's own width (its `width`), so a small
     * piece is never enlarged; it is then centred.
     * `contain`: as large as fits inside a sized box, centred by the box.
     * Either way the whole piece shows at its own aspect ratio; this
     * component never crops.
     */
    fit?: 'width' | 'contain';
    /**
     * With `fit="width"`: also no taller than this CSS length (e.g.
     * `70svh`). The width is worked out from the image's proportions, so
     * the box is exactly the image's shape before and after it loads.
     */
    maxHeight?: string;
    /** `lazy` by default; use `eager` for an image in the first screen. */
    loading?: 'lazy' | 'eager';
    /** `false` where the picture is part of something dragged (a tile's photographs). */
    draggable?: boolean;
    /** Added to the picture's own style: a thumbnail's mask (ArtworkThumbnail). */
    style?: CSSProperties;
    className?: string;
};

/**
 * An artwork image, shown whole. width and height reserve its space before
 * it loads, so the page does not jump. A list draws a piece's picture with
 * ArtworkThumbnail, which uses this for a picture at its own proportions.
 */
export function ArtworkImage({
    image,
    fit = 'width',
    maxHeight,
    loading = 'lazy',
    draggable,
    style,
    className,
}: ArtworkImageProps) {
    const bounded = fit === 'width' && maxHeight !== undefined;

    return (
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
            style={
                bounded
                    ? {
                          ...style,
                          width: `min(100%, ${image.width}px, calc(${maxHeight} * ${image.width / image.height}))`,
                      }
                    : style
            }
            className={cn(
                'block',
                fit === 'width'
                    ? 'mx-auto h-auto max-w-full'
                    : 'h-auto max-h-full w-auto max-w-full',
                className,
            )}
        />
    );
}
