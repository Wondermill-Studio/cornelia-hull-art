import type { ComponentProps, Ref } from 'react';
import { MasonryGrid } from '@/components/site/masonry-grid';
import { cn } from '@/lib/utils';

/**
 * The width a picture in an exhibition's grid is drawn at, by the width of
 * the window, for the `sizes` of a tile's picture: what is left of the
 * window after the page's and the panel's padding and the panel's border
 * (ExhibitionPage), shared between the grid's columns less their gaps
 * (MasonryGrid: one column until the grid is 20rem wide, two until 48rem,
 * then three), less the tile's own padding (ExhibitionTile). The browser
 * picks the file to fetch from this before anything is laid out, so it has
 * to be the real width: said too wide, a phone fetches a file several
 * times larger than it can show; too narrow, a large screen stretches a
 * small one. Change it with any of those paddings; public-gallery.spec.ts
 * checks that it agrees with the page.
 */
export const exhibitionTileSizes = [
    '(min-width: 1024px) calc((100vw - 298px) / 3 - 32px)',
    '(min-width: 914px) calc((100vw - 202px) / 3 - 32px)',
    '(min-width: 640px) calc((100vw - 160px) / 2 - 32px)',
    '(min-width: 378px) calc((100vw - 72px) / 2 - 24px)',
    'calc(100vw - 82px)',
].join(', ');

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
 * order given. Each child becomes a list item; list props such as
 * `aria-label` go to the list.
 */
export function ExhibitionGrid({
    refreshed = false,
    ref,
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
            <MasonryGrid {...props} />
        </div>
    );
}
