import { router } from '@inertiajs/react';
import { DollarSign, Layers, Tag } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import {
    ArtworkLabelsToggle,
    ExhibitionControls,
    ExhibitionEmpty,
    ExhibitionGrid,
    ExhibitionHeader,
    exhibitionLayout,
    ExhibitionPage,
    ExhibitionStatus,
    exhibitionTileSizes,
} from '@/components/exhibition';
import { FilterMenu } from '@/components/filter-menu';
import { ArtworkCard } from '@/components/site/artwork-card';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { publicPage } from '@/layouts/public-layout';
import { useArtworkLabelsHidden } from '@/lib/artwork-labels';
import { cn } from '@/lib/utils';
import { useArrivedEarlier, useIsLeavingPage, useOwnPage } from '@/motion';
import type { GalleryFilterOption, PieceCard, PublicPageProps } from '@/types';

type GalleryProps = PublicPageProps & {
    filters: {
        collection?: string | null;
        subject?: string | null;
        /** `for-sale` or `prints`; nothing when everything is shown. */
        purchase?: string | null;
        collections: GalleryFilterOption[];
        subjects: GalleryFilterOption[];
        /**
         * What can be bought: all, for sale, has prints. Empty while the
         * shop is off or nothing on the site can be bought.
         */
        purchases: GalleryFilterOption[];
        /** The words for every filter that is on, in the order they are offered. */
        chosen: string[];
        /** The gallery with every filter cleared, when any is on. */
        clearHref?: string | null;
    };
    pieces: PieceCard[];
    pagination: {
        page: number;
        perPage: number;
        total: number;
        nextHref: string | null;
        previousHref: string | null;
    };
};

function count(total: number): string {
    return `${total} ${total === 1 ? 'piece' : 'pieces'}`;
}

/**
 * The address of another page of the same gallery: the address she came
 * to (kept while more pieces load), with its page number changed.
 */
function pageHref(url: string, page: number): string {
    const address = new URL(url, 'http://localhost');

    if (page > 1) {
        address.searchParams.set('page', String(page));
    } else {
        address.searchParams.delete('page');
    }

    return address.pathname + address.search;
}

/**
 * How far below the window "More pieces" may be when the next batch is
 * asked for: a window and a half, so that at a brisk scroll the pieces
 * are there before the end of the list is (in a tall window a fixed 600
 * pixels let the footer come into view and be pushed out again at every
 * batch). Never less than 600 pixels, and never more than 1800: a batch
 * adds more than that to the page, so one batch arriving cannot call for
 * the next by itself. Read when the watch on the link is set up, which is
 * again after every batch; nothing listens for the window changing size.
 */
function lookAhead(): number {
    return Math.min(1800, Math.max(600, Math.round(window.innerHeight * 1.5)));
}

/**
 * The gallery: three compact filters beside the title (collection,
 * subject, and what can be bought), each an icon that opens a menu of
 * links with real addresses (FilterMenu), and a masonry grid of every
 * public piece. A filter that is on is filled and shows its choice; the
 * line under the title says what is chosen and offers to clear it. More pieces load
 * as she nears the end of the page; "More pieces" underneath is a plain
 * link with the real address of the next page. They join the one grid,
 * which never moves a piece already on the screen (MasonryGrid).
 *
 * After the filters, a toggle puts the words under the pieces away, for
 * looking at the pieces alone (ArtworkLabelsToggle).
 *
 * The page's composition, the grid and the tile are the exhibition's
 * (components/exhibition), shared with made to order. What is the
 * gallery's own is here: its filters, its batches and their addresses,
 * where focus goes, its words, and what is said of a piece (ArtworkCard).
 *
 * The address stays the one she came to while more pieces load, so each
 * batch is also written into the browser's history entry (`keep` below):
 * Back from a piece then shows every batch she had loaded, at her place.
 *
 * It rises into view over the theme's scenery (docs/motion.md). Choosing a
 * filter or loading more pieces is the same page with new data: no page
 * transition plays; after a filter the grid alone fades in.
 */
export default function Gallery({ filters, pieces, pagination }: GalleryProps) {
    const [loading, setLoading] = useState(false);
    // The address of a batch that could not be fetched. While it is the
    // next one, nothing more loads by itself: "More pieces" is the way to
    // try again. Asking again at once, as often as the link is in view,
    // would turn a short outage into a stream of requests.
    const [failedHref, setFailedHref] = useState<string | null>(null);
    // The same, known at once: the observer below can still report the
    // link in view after the failure and before this page is drawn again.
    const failedAt = useRef<string | null>(null);
    const more = useRef<HTMLAnchorElement>(null);
    const list = useRef<HTMLDivElement>(null);
    const shown = pieces.length;
    const labelsHidden = useArtworkLabelsHidden();
    const firstPage =
        pagination.page - Math.ceil(shown / pagination.perPage) + 1;
    const firstShown = (Math.max(firstPage, 1) - 1) * pagination.perPage + 1;
    // Shown again after a filter was chosen, not arriving with the page.
    const refreshed = useArrivedEarlier();
    const nextHref = pagination.nextHref;
    // The page before the first batch shown, if she did not start at the
    // beginning (pagination.previousHref is the one before the last batch).
    const { url } = useOwnPage();
    // Only above pieces: with none shown there is no batch before them
    // (a filter nothing matches, on whatever page of it).
    const earlierHref =
        shown > 0 && firstPage > 1 ? pageHref(url, firstPage - 1) : null;
    const failed = nextHref !== null && failedHref === nextHref;

    // Where to put the focus when the batch on its way arrives: the first
    // new piece, when "More pieces" was chosen by keyboard (or pressed while
    // a batch was already loading because she had scrolled near the end).
    const focusAfter = useRef<number | null>(null);
    const inFlight = useRef(false);
    // Still on the screen for its exit, but no longer the page of the
    // address: nothing more is loaded (docs/motion.md).
    const leaving = useIsLeavingPage();

    const loadMore = (focusNew: boolean) => {
        if (!nextHref || leaving) {
            return;
        }

        // By itself (she scrolled near the end), a batch that failed is
        // not asked for again; chosen by her, it is.
        if (!focusNew && failedAt.current === nextHref) {
            return;
        }

        if (focusNew) {
            focusAfter.current = shown;
        }

        // A ref, not the state: two calls before the next render (scrolling
        // and a key press together) must not start two visits, the second
        // cancelling the first.
        if (inFlight.current) {
            return;
        }

        inFlight.current = true;
        failedAt.current = null;
        setLoading(true);
        setFailedHref(null);

        // Said here, beside the link, not by the site's notice (which is
        // for a page she asked for): returning false keeps the failure to
        // this page.
        const failedToLoad = () => {
            focusAfter.current = null;
            failedAt.current = nextHref;
            setFailedHref(nextHref);

            return false;
        };

        router.visit(nextHref, {
            only: ['pieces', 'pagination'],
            preserveScroll: true,
            preserveState: true,
            preserveUrl: true,
            // In the background: it neither stops a page she has chosen
            // meanwhile from arriving nor is applied once she has left
            // (Inertia cancels it when the page changes).
            async: true,
            onHttpException: failedToLoad,
            onNetworkError: failedToLoad,
            onFinish: () => {
                inFlight.current = false;
                setLoading(false);
            },
            onSuccess: () => {
                // `preserveUrl` leaves the browser's history entry as it
                // was: with the first batch only. Write the page as it is
                // now into it, so Back from a piece shows all of this.
                router.replace({ preserveScroll: true, preserveState: true });

                const first = focusAfter.current;
                focusAfter.current = null;

                if (first === null) {
                    return;
                }

                // Keyboard: go on from the first piece that arrived.
                window.requestAnimationFrame(() => {
                    list.current
                        ?.querySelectorAll<HTMLAnchorElement>('a[href]')
                        [first]?.focus();
                });
            },
        });
    };

    // Load the next batch before she reaches the end of the page.
    const onNearEnd = useEffectEvent(() => loadMore(false));

    useEffect(() => {
        const target = more.current;

        if (
            !target ||
            !nextHref ||
            failed ||
            leaving ||
            !('IntersectionObserver' in window)
        ) {
            return;
        }

        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    onNearEnd();
                }
            },
            { rootMargin: `0px 0px ${lookAhead()}px 0px` },
        );

        observer.observe(target);

        return () => observer.disconnect();
    }, [nextHref, loading, failed, leaving]);

    // Nothing on the site at all, which no choice of hers made: the page
    // says so as an exhibition with nothing in it does (ExhibitionEmpty).
    const nothingYet = pagination.total === 0 && filters.chosen.length === 0;

    const status =
        pagination.total === 0
            ? 'No pieces match this choice.'
            : [
                  filters.chosen.length > 0
                      ? `${count(pagination.total)}: ${filters.chosen.join(', ')}`
                      : count(pagination.total),
                  shown < pagination.total ? `${shown} shown` : undefined,
              ]
                  .filter(Boolean)
                  .join(' · ');

    const filtered =
        filters.collections.length > 1 ||
        filters.subjects.length > 1 ||
        filters.purchases.length > 1;

    return (
        <ExhibitionPage titleId="gallery-title" count={shown}>
            <ExhibitionHeader
                title="Gallery"
                id="gallery-title"
                controls={
                    <div className="flex flex-wrap items-center gap-2 sm:justify-end">
                        {filtered && (
                            <ExhibitionControls
                                label="Filter the gallery"
                                data-test="gallery-filters"
                            >
                                {filters.collections.length > 1 && (
                                    <FilterMenu
                                        label="Collection"
                                        icon={Layers}
                                        options={filters.collections}
                                        value={filters.collection ?? 'all'}
                                        link={SiteLink}
                                    />
                                )}
                                {filters.subjects.length > 1 && (
                                    <FilterMenu
                                        label="Subject"
                                        icon={Tag}
                                        options={filters.subjects}
                                        value={filters.subject ?? 'all'}
                                        link={SiteLink}
                                    />
                                )}
                                {filters.purchases.length > 1 && (
                                    <FilterMenu
                                        label="Purchasing"
                                        icon={DollarSign}
                                        options={filters.purchases}
                                        value={filters.purchase ?? 'all'}
                                        link={SiteLink}
                                        align="end"
                                    />
                                )}
                            </ExhibitionControls>
                        )}
                        {shown > 0 && <ArtworkLabelsToggle />}
                    </div>
                }
            />

            {nothingYet ? (
                <ExhibitionEmpty>
                    There is nothing in the gallery yet.
                </ExhibitionEmpty>
            ) : (
                <ExhibitionStatus
                    action={
                        filters.clearHref && (
                            <MoreLink
                                href={filters.clearHref}
                                plain
                                className="text-small"
                            >
                                Clear filters
                            </MoreLink>
                        )
                    }
                >
                    {status}
                </ExhibitionStatus>
            )}

            {earlierHref && (
                <MoreLink href={earlierHref} plain>
                    ← Earlier pieces
                </MoreLink>
            )}

            {shown > 0 && (
                <ExhibitionGrid
                    ref={list}
                    refreshed={refreshed}
                    aria-label={`Pieces ${firstShown} to ${firstShown + shown - 1} of ${pagination.total}`}
                >
                    {pieces.map((piece, position) => (
                        <ArtworkCard
                            key={piece.slug}
                            href={piece.href}
                            title={piece.title}
                            image={{
                                ...piece.image,
                                sizes: exhibitionTileSizes,
                            }}
                            photos={piece.photos}
                            draggableImage={false}
                            labelsHidden={labelsHidden}
                            medium={piece.medium}
                            year={piece.year}
                            original={piece.original}
                            print={piece.print}
                            loading={position < 3 ? 'eager' : 'lazy'}
                        />
                    ))}
                </ExhibitionGrid>
            )}

            {nextHref && (
                <div className="flex flex-col items-center gap-3 pt-2">
                    {failed && (
                        <p
                            role="alert"
                            data-test="gallery-more-failed"
                            className="max-w-xl text-center text-small text-muted-foreground"
                        >
                            The next pieces could not be loaded. Choose “More
                            pieces” to try again.
                        </p>
                    )}
                    <SiteLink
                        native
                        ref={more}
                        href={nextHref}
                        aria-busy={loading || undefined}
                        onClick={(event: MouseEvent) => {
                            if (
                                event.metaKey ||
                                event.ctrlKey ||
                                event.shiftKey ||
                                event.button !== 0
                            ) {
                                return;
                            }

                            event.preventDefault();
                            loadMore(true);
                        }}
                        className={cn(
                            'inline-flex min-h-11 items-center rounded-full bg-secondary px-6 py-2.5 text-small font-semibold text-secondary-foreground underline-offset-4 hover:underline',
                            focusRing,
                        )}
                    >
                        {loading ? 'Loading more pieces…' : 'More pieces'}
                    </SiteLink>
                </div>
            )}
        </ExhibitionPage>
    );
}

/*
 * The scenery stays while the gallery rises over it, as every exhibition
 * page has it.
 */
Gallery.layout = publicPage(exhibitionLayout);
