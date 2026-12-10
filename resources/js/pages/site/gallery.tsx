import { router } from '@inertiajs/react';
import { DollarSign, Layers, Tag } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import { FilterMenu } from '@/components/filter-menu';
import { ArtworkCard } from '@/components/site/artwork-card';
import { MasonryGrid } from '@/components/site/masonry-grid';
import { Panel } from '@/components/site/panel';
import { SceneryStage } from '@/components/site/scenery-stage';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import {
    PageMotion,
    PageScenery,
    useArrivedEarlier,
    useIsLeavingPage,
    useOwnPage,
} from '@/motion';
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

/**
 * The width a picture in the grid is drawn at, by the width of the window:
 * what is left of it after the page's and the panel's padding and the
 * panel's border, shared between the grid's columns less their gaps
 * (MasonryGrid: one column until the grid is 20rem wide, two until 48rem,
 * then three), less the tile's own padding. The browser picks the file to
 * fetch from this before anything is laid out, so it has to be the real
 * width: said too wide, a phone fetches a file several times larger than
 * it can show; too narrow, a large screen stretches a small one. Change
 * it with any of those paddings; public-gallery.spec.ts checks that it
 * agrees with the page.
 */
const cardSizes = [
    '(min-width: 1024px) calc((100vw - 298px) / 3 - 32px)',
    '(min-width: 914px) calc((100vw - 202px) / 3 - 32px)',
    '(min-width: 640px) calc((100vw - 160px) / 2 - 32px)',
    '(min-width: 378px) calc((100vw - 72px) / 2 - 24px)',
    'calc(100vw - 82px)',
].join(', ');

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
 * The gallery: three compact filters beside the title (collection,
 * subject, and what can be bought), each an icon that opens a menu of
 * links with real addresses (FilterMenu), and a masonry grid of every
 * public piece. A filter that is on is filled and shows its choice; the
 * line under the title says what is chosen and offers to clear it. More pieces load
 * as she nears the end of the page; "More pieces" underneath is a plain
 * link with the real address of the next page. They join the one grid,
 * which never moves a piece already on the screen (MasonryGrid).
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
    const more = useRef<HTMLAnchorElement>(null);
    const list = useRef<HTMLDivElement>(null);
    const shown = pieces.length;
    const firstPage =
        pagination.page - Math.ceil(shown / pagination.perPage) + 1;
    const firstShown = (Math.max(firstPage, 1) - 1) * pagination.perPage + 1;
    // Shown again after a filter was chosen, not arriving with the page.
    const refreshed = useArrivedEarlier();
    const nextHref = pagination.nextHref;
    // The page before the first batch shown, if she did not start at the
    // beginning (pagination.previousHref is the one before the last batch).
    const { url } = useOwnPage();
    const earlierHref = firstPage > 1 ? pageHref(url, firstPage - 1) : null;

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
        setLoading(true);
        router.visit(nextHref, {
            only: ['pieces', 'pagination'],
            preserveScroll: true,
            preserveState: true,
            preserveUrl: true,
            // In the background: it neither stops a page she has chosen
            // meanwhile from arriving nor is applied once she has left
            // (Inertia cancels it when the page changes).
            async: true,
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
            { rootMargin: '0px 0px 600px 0px' },
        );

        observer.observe(target);

        return () => observer.disconnect();
    }, [nextHref, loading, leaving]);

    const status =
        pagination.total === 0
            ? filters.chosen.length > 0
                ? 'No pieces match this choice.'
                : 'There is nothing in the gallery yet.'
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
        <div className="relative isolate overflow-x-clip">
            <div
                aria-hidden="true"
                className="pointer-events-none absolute inset-x-0 top-0 -z-10 h-[clamp(34rem,54vw,56rem)]"
            >
                <PageScenery className="relative size-full">
                    <SceneryStage variant="hero" extendedFade priority />
                </PageScenery>
            </div>

            <div className="px-3 pt-24 pb-12 sm:px-10 sm:pt-32 lg:px-18 lg:pt-40">
                <Panel
                    asChild
                    className="mx-auto max-w-[88rem] p-4 sm:p-8 lg:p-12"
                >
                    <PageMotion
                        as="section"
                        aria-labelledby="gallery-title"
                        className="flex flex-col gap-6 lg:gap-8"
                    >
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
                            <h1
                                id="gallery-title"
                                className="text-h1 lg:text-display"
                            >
                                Gallery
                            </h1>
                            {filtered && (
                                <div
                                    role="group"
                                    aria-label="Filter the gallery"
                                    data-test="gallery-filters"
                                    className="flex flex-wrap items-center gap-2 sm:justify-end"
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
                                </div>
                            )}
                        </div>

                        <div className="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                            <p
                                role="status"
                                className="text-small text-muted-foreground"
                            >
                                {status}
                            </p>
                            {filters.clearHref && (
                                <MoreLink
                                    href={filters.clearHref}
                                    plain
                                    className="text-small"
                                >
                                    Clear filters
                                </MoreLink>
                            )}
                        </div>

                        {earlierHref && (
                            <MoreLink href={earlierHref} plain>
                                ← Earlier pieces
                            </MoreLink>
                        )}

                        {shown > 0 && (
                            <div
                                ref={list}
                                className={cn(
                                    refreshed &&
                                        'animate-in ease-standard animation-duration-slow fade-in-0',
                                )}
                            >
                                <MasonryGrid
                                    aria-label={`Pieces ${firstShown} to ${firstShown + shown - 1} of ${pagination.total}`}
                                >
                                    {pieces.map((piece, position) => (
                                        <ArtworkCard
                                            key={piece.slug}
                                            href={piece.href}
                                            title={piece.title}
                                            image={{
                                                ...piece.image,
                                                sizes: cardSizes,
                                            }}
                                            photos={piece.photos}
                                            draggableImage={false}
                                            medium={piece.medium}
                                            year={piece.year}
                                            original={piece.original}
                                            print={piece.print}
                                            loading={
                                                position < 3 ? 'eager' : 'lazy'
                                            }
                                        />
                                    ))}
                                </MasonryGrid>
                            </div>
                        )}

                        {nextHref && (
                            <div className="flex justify-center pt-2">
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
                                    {loading
                                        ? 'Loading more pieces…'
                                        : 'More pieces'}
                                </SiteLink>
                            </div>
                        )}
                    </PageMotion>
                </Panel>
            </div>
        </div>
    );
}

/*
 * The scenery stays while the gallery rises over it, a little larger and
 * higher than on the home page, as on the approved boards.
 */
Gallery.layout = publicPage({
    header: 'overlay',
    scenery: { scale: 1.035, y: -18 },
    transition: { preset: 'rise', scope: 'parts' },
});
