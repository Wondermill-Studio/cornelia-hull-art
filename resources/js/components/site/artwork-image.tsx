import { cn } from '@/lib/utils';
import type { ArtworkImageData } from '@/types';

type ArtworkImageProps = {
    image: ArtworkImageData;
    /**
     * `width` (default): fill the container's width, height follows.
     * `contain`: as large as fits inside a sized box, centred by the box.
     * Either way the whole piece shows at its own aspect ratio; artwork is
     * never cropped.
     */
    fit?: 'width' | 'contain';
    /** `lazy` by default; use `eager` for an image in the first screen. */
    loading?: 'lazy' | 'eager';
    className?: string;
};

/**
 * An artwork image, shown whole. width and height reserve its space before
 * it loads, so the page does not jump.
 */
export function ArtworkImage({
    image,
    fit = 'width',
    loading = 'lazy',
    className,
}: ArtworkImageProps) {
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
            className={cn(
                'block',
                fit === 'width'
                    ? 'h-auto w-full'
                    : 'h-auto max-h-full w-auto max-w-full',
                className,
            )}
        />
    );
}
