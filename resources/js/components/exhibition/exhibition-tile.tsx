import type { ReactNode } from 'react';
import {
    TilePhotoDots,
    TilePhotoFrame,
    useDragIsNotAClick,
    useTilePhotos,
} from '@/components/exhibition/tile-photos';
import type { TileFirstPhoto } from '@/components/exhibition/tile-photos';
import { ArtworkThumbnail } from '@/components/site/artwork-thumbnail';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { resolveMask } from '@/lib/thumbnail/mask';
import type { MaskChoice } from '@/lib/thumbnail/mask';
import { cn } from '@/lib/utils';
import type { TilePhoto } from '@/types';

/** A tile that never has other photographs to cycle through. */
const noPhotos: TilePhoto[] = [];

type ExhibitionTileProps = {
    /**
     * The tile's picture, shown whole. It gives the tile its shape. With
     * `photos` it is the first of them.
     */
    image: TileFirstPhoto;
    /**
     * A mask of this list's own for the picture, or `false` for none.
     * Left out, the picture's own mask is used, if it has one.
     */
    mask?: MaskChoice;
    /**
     * The other photographs of what the tile shows. Given any, the tile
     * shows a dot for each photograph and a visitor can go through them
     * inside the tile (tile-photos.tsx): they cover the first picture's
     * frame.
     */
    photos?: TilePhoto[];
    /**
     * `false` where the browser's own drag must not pick the tile's
     * picture up and carry it off: neither the picture nor, by it, the
     * tile's link is then draggable. A tile with `photos` is always so,
     * because its picture is dragged across.
     */
    draggableImage?: boolean;
    /** The tile's name, under the picture; also names its photographs. */
    title: string;
    /**
     * A short line beside the title, in the quiet colour: a piece's
     * "Painted stone · 2019". Nothing when left out.
     */
    detail?: ReactNode;
    /**
     * Whatever else the list says of it, under the title: what can be
     * bought and for how much, a state, a few words. The list that shows
     * the tile decides what that is and draws it; the tile only gives it
     * its place. It is inside the tile's link, so it holds no control.
     */
    children?: ReactNode;
    /** Makes the whole tile a link. */
    href?: string;
    /**
     * `tile` (default): on a tile, for frosted panels. `plain`: picture
     * and caption straight on the page.
     */
    surface?: 'tile' | 'plain';
    loading?: 'lazy' | 'eager';
    className?: string;
};

/**
 * One thing in an exhibition: its picture, whole, its title, and what the
 * list that shows it has to say of it. It knows nothing of pieces, series
 * or prices: a list gives it a picture, words and, as `children`, its own
 * notes (the gallery's ArtworkCard gives a piece's; made to order a
 * series'). Anything left out is simply not shown.
 *
 * With `photos`, the tile is a link and, beside it, a row of dots over the
 * foot of the picture: buttons cannot go inside a link. The link is still
 * the whole tile, with one place in the tab order.
 */
export function ExhibitionTile({
    image,
    mask,
    photos = noPhotos,
    draggableImage,
    title,
    detail,
    children,
    href,
    surface = 'tile',
    loading,
    className,
}: ExhibitionTileProps) {
    const cycle = useTilePhotos(image, photos);
    const cycles = cycle.count > 1;
    const shape = resolveMask(mask, image.mask);
    // Where a list asks that nothing be picked up, a drag across the one
    // picture must not end as a click either (the frame's rule, below).
    const dragNotClick = useDragIsNotAClick();
    const guarded = draggableImage === false && !cycles && Boolean(href);

    const picture = (
        <ArtworkThumbnail
            thumbnail={image}
            mask={shape ?? false}
            loading={loading}
            draggable={draggableImage === false ? false : undefined}
        />
    );

    const tile = (
        <figure
            className={cn(
                'flex flex-col gap-2.5',
                surface === 'tile' && 'rounded-tile bg-tile p-3 sm:p-4',
                !href && !cycles && className,
            )}
        >
            {cycles ? (
                <TilePhotoFrame cycle={cycle} mask={shape} loading={loading} />
            ) : guarded ? (
                // A box of no size of its own: it only hears the pointer.
                <div className="contents" {...dragNotClick.picture}>
                    {picture}
                </div>
            ) : (
                picture
            )}
            <figcaption className="flex flex-col gap-2">
                <div className="flex flex-wrap items-baseline justify-between gap-x-2.5 gap-y-0.5">
                    <span
                        data-tile-title=""
                        className={cn(
                            'font-heading text-h4',
                            href && 'underline-offset-4 group-hover:underline',
                        )}
                    >
                        {title}
                    </span>
                    {detail && (
                        <span className="text-small text-muted-foreground">
                            {detail}
                        </span>
                    )}
                </div>
                {children}
            </figcaption>
        </figure>
    );

    if (!cycles) {
        return href ? (
            <SiteLink
                href={href}
                draggable={draggableImage === false ? false : undefined}
                className={cn('group block rounded-tile', focusRing, className)}
                {...(guarded ? dragNotClick.link : undefined)}
            >
                {tile}
            </SiteLink>
        ) : (
            tile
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
                    {tile}
                </SiteLink>
            ) : (
                tile
            )}
            {/*
             * The dots, over the foot of the picture: a box of the frame's
             * own place and shape (the tile's padding, the first picture's
             * proportions, never wider than the picture), laid over the
             * tile and letting everything but the dots through.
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
