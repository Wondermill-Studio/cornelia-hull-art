import { ArtworkThumbnail } from '@/components/site/artwork-thumbnail';
import { CommerceFlags } from '@/components/site/commerce-flags';
import { focusRing, SiteLink } from '@/components/site/site-link';
import {
    TilePhotoDots,
    TilePhotoFrame,
    useTilePhotos,
} from '@/components/site/tile-photos';
import type { TileFirstPhoto } from '@/components/site/tile-photos';
import { resolveMask } from '@/lib/thumbnail/mask';
import type { MaskChoice } from '@/lib/thumbnail/mask';
import { cn } from '@/lib/utils';
import type { OriginalFlag, PrintFlag, TilePhoto } from '@/types';

/** A card that never has other photographs to cycle through. */
const noPhotos: TilePhoto[] = [];

type ArtworkCardProps = {
    /**
     * The card's picture: the piece's authored thumbnail, or its cover
     * photograph, whole. It gives the card its shape. With `photos` it is
     * the first of them.
     */
    image: TileFirstPhoto;
    /**
     * A mask of this list's own for the picture, or `false` for none.
     * Left out, the thumbnail's own mask is used, if it has one.
     */
    mask?: MaskChoice;
    /**
     * The piece's other photographs. Given any, the card shows a dot for
     * each photograph and a visitor can go through them inside the card
     * (tile-photos.tsx): they cover the first picture's frame.
     */
    photos?: TilePhoto[];
    /**
     * `false` where the browser's own drag must not pick the card's
     * picture up and carry it off (the gallery's tiles): neither the
     * picture nor, by it, the card's link is then draggable. A card with
     * `photos` is always so, because its picture is dragged across.
     */
    draggableImage?: boolean;
    title: string;
    /** e.g. "Painted stone" or "Framed painting · 2 faces". */
    medium?: string;
    year?: string | number;
    /** The original: for sale (with its price), on hold or sold. */
    original?: OriginalFlag;
    /** Prints that can be bought now, with their lowest price. */
    print?: PrintFlag;
    /**
     * A price that is not an original's or a print's, already formatted:
     * a made-to-order series' "From $85".
     */
    price?: string;
    /** Makes the whole card a link. */
    href?: string;
    /**
     * `tile` (default): on a tile, for frosted panels. `plain`: image and
     * caption straight on the page.
     */
    surface?: 'tile' | 'plain';
    loading?: 'lazy' | 'eager';
    className?: string;
};

/**
 * An artwork in a gallery: its picture (her thumbnail of it, or its cover
 * photograph, whole), its title and whatever else is known about it.
 * Anything left out is simply not shown.
 *
 * With `photos`, the card is a link and, beside it, a row of dots over the
 * foot of the picture: buttons cannot go inside a link. The link is still
 * the whole card, with one place in the tab order.
 */
export function ArtworkCard({
    image,
    mask,
    photos = noPhotos,
    draggableImage,
    title,
    medium,
    year,
    original,
    print,
    price,
    href,
    surface = 'tile',
    loading,
    className,
}: ArtworkCardProps) {
    const meta = [medium, year].filter(Boolean).join(' · ');
    const cycle = useTilePhotos(image, photos);
    const cycles = cycle.count > 1;
    const shape = resolveMask(mask, image.mask);

    const card = (
        <figure
            className={cn(
                'flex flex-col gap-2.5',
                surface === 'tile' && 'rounded-tile bg-tile p-3 sm:p-4',
                !href && !cycles && className,
            )}
        >
            {cycles ? (
                <TilePhotoFrame cycle={cycle} mask={shape} loading={loading} />
            ) : (
                <ArtworkThumbnail
                    thumbnail={image}
                    mask={shape ?? false}
                    loading={loading}
                    draggable={draggableImage === false ? false : undefined}
                />
            )}
            <figcaption className="flex flex-col gap-2">
                <div className="flex flex-wrap items-baseline justify-between gap-x-2.5 gap-y-0.5">
                    <span
                        className={cn(
                            'font-heading text-h4',
                            href && 'underline-offset-4 group-hover:underline',
                        )}
                    >
                        {title}
                    </span>
                    {meta && (
                        <span className="text-small text-muted-foreground">
                            {meta}
                        </span>
                    )}
                </div>
                <CommerceFlags original={original} print={print} />
                {price && (
                    <span className="text-small font-semibold">{price}</span>
                )}
            </figcaption>
        </figure>
    );

    if (!cycles) {
        return href ? (
            <SiteLink
                href={href}
                draggable={draggableImage === false ? false : undefined}
                className={cn('group block rounded-tile', focusRing, className)}
            >
                {card}
            </SiteLink>
        ) : (
            card
        );
    }

    return (
        <div className={cn('relative', className)} {...cycle.tileProps}>
            {href ? (
                <SiteLink
                    href={href}
                    draggable={false}
                    className={cn('group block rounded-tile', focusRing)}
                >
                    {card}
                </SiteLink>
            ) : (
                card
            )}
            {/*
             * The dots, over the foot of the picture: a box of the frame's
             * own place and shape (the card's padding, the first picture's
             * proportions, never wider than the picture), laid over the
             * card and letting everything but the dots through.
             */}
            <div
                className={cn(
                    'pointer-events-none absolute inset-x-0 top-0',
                    surface === 'tile' && 'p-3 sm:p-4',
                )}
            >
                <div
                    className="relative mx-auto w-full"
                    style={{
                        maxWidth: image.width,
                        aspectRatio: `${image.width} / ${image.height}`,
                    }}
                >
                    <TilePhotoDots cycle={cycle} title={title} />
                </div>
            </div>
        </div>
    );
}
