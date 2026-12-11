import type { ComponentProps, Ref } from 'react';
import { MasonryGrid } from '@/components/site/masonry-grid';
import { cn } from '@/lib/utils';

/**
 * The width a picture in an exhibition's grid is drawn at, by the width of
 * the window, for the `sizes` of a tile's picture: what is left of the
 * window after the page's and the panel's padding and the panel's border
 * (ExhibitionPage), shared between the grid's columns less their gaps
 * (MasonryGrid: one column until the grid is 18.75rem wide, two until
 * 48rem, then three), less the tile's own padding (ExhibitionTile). The
 * browser picks the file to fetch from this before anything is laid out,
 * so it has to be the real width: said too wide, a phone fetches a file
 * several times larger than it can show; too narrow, a large screen
 * stretches a small one. The panel is never wider than 88rem, which it
 * reaches in a window of 1552 pixels: from there a picture's place no
 * longer grows with the window, and the first entry says so (without it
 * a very wide screen fetched the largest file for a place of 386
 * pixels). Change it with any of those paddings; public-gallery.spec.ts
 * checks that it agrees with the page.
 */
export const exhibitionTileSizes = tileSizes(358);

/**
 * The same for a `roomy` grid, whose second column comes at 28rem of its
 * own width: a window of 506 pixels.
 */
export const roomyExhibitionTileSizes = tileSizes(506);

/** @param second The narrowest window, in pixels, in which the grid has two columns. */
function tileSizes(second: number): string {
    return [
        '(min-width: 1552px) 386px',
        '(min-width: 1024px) calc((100vw - 298px) / 3 - 32px)',
        '(min-width: 914px) calc((100vw - 202px) / 3 - 32px)',
        '(min-width: 640px) calc((100vw - 160px) / 2 - 32px)',
        `(min-width: ${second}px) calc((100vw - 72px) / 2 - 24px)`,
        'calc(100vw - 82px)',
    ].join(', ');
}

type ExhibitionGridProps = Omit<ComponentProps<typeof MasonryGrid>, 'ref'> & {
    /**
     * The same exhibition shown again with other things in it (a filter
     * was chosen), not arriving with the page: the grid alone fades in.
     */
    refreshed?: boolean;
    /** The element around the list, e.g. to find a tile's link in. */
    ref?: Ref<HTMLDivElement>;
};

/**
 * An exhibition's tiles: a masonry of whole tiles (MasonryGrid, which has
 * the columns, the places and the fading in of tiles added later), in the
 * order given. `roomy` is for tiles with sentences in them (made to
 * order): one column on a phone, where the gallery's have two. Each child becomes a list item; list props such as
 * `aria-label` go to the list.
 */
export function ExhibitionGrid({
    refreshed = false,
    ref,
    className,
    ...props
}: ExhibitionGridProps) {
    return (
        <div
            ref={ref}
            className={cn(
                refreshed &&
                    'animate-in ease-standard animation-duration-slow fade-in-0',
            )}
        >
            <MasonryGrid
                className={cn(
                    // Two columns in a narrow grid (a phone): the tiles'
                    // titles take a quieter step, so that a name of a few
                    // words does not run to three lines under a small
                    // picture. Never cut short. A `roomy` grid has one
                    // column at these widths, and its titles stay.
                    !props.roomy &&
                        '@min-[18.75rem]:@max-[26rem]:[&_[data-tile-title]]:text-h5',
                    className,
                )}
                {...props}
            />
        </div>
    );
}
