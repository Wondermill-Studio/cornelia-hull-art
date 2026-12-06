import { router, usePage } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import { ArtworkCard } from '@/components/site/artwork-card';
import { FilterPills } from '@/components/site/filter-pills';
import { MasonryGrid } from '@/components/site/masonry-grid';
import { Panel } from '@/components/site/panel';
import { SceneryImage } from '@/components/site/scenery-image';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import PublicLayout from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import type { GalleryFilterOption, PieceCard, PublicPageProps } from '@/types';

type GalleryProps = PublicPageProps & {
    filters: {
        collection?: string | null;
        subject?: string | null;
        collections: GalleryFilterOption[];
        subjects: GalleryFilterOption[];
        /** The names of the chosen collection and subject. */
        chosen: string[];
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

/** What the grid's images are drawn at, by the width of the page. */
const cardSizes =
    '(min-width: 1440px) 400px, (min-width: 1024px) 30vw, (min-width: 768px) 45vw, 50vw';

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

/** The pieces in batches of one page each, as they were loaded. */
function batches(pieces: PieceCard[], size: number): PieceCard[][] {
    const result: PieceCard[][] = [];

    for (let start = 0; start < pieces.length; start += size) {
        result.push(pieces.slice(start, start + size));
    }

    return result;
}

/**
 * The gallery: filter pills for collection and subject (links with real
 * addresses), and a masonry grid of every public piece. More pieces load
 * as she nears the end of the page; "More pieces" underneath is a plain
 * link to the next page that also works without scripts. Each loaded
 * batch is a grid of its own, so pieces already on the screen never move
 * when more arrive.
 */
export default function Gallery({
    site,
    meta,
    filters,
    pieces,
    pagination,
}: GalleryProps) {
    const [loading, setLoading] = useState(false);
    const more = useRef<HTMLAnchorElement>(null);
    const list = useRef<HTMLDivElement>(null);
    const groups = batches(pieces, pagination.perPage);
    const firstPage = pagination.page - groups.length + 1;
    const shown = pieces.length;
    const nextHref = pagination.nextHref;
    // The page before the first batch shown, if she did not start at the
    // beginning (pagination.previousHref is the one before the last batch).
    const { url } = usePage();
    const earlierHref = firstPage > 1 ? pageHref(url, firstPage - 1) : null;

    // Where to put the focus when the batch on its way arrives: the first
    // new piece, when "More pieces" was chosen by keyboard (or pressed while
    // a batch was already loading because she had scrolled near the end).
    const focusAfter = useRef<number | null>(null);
    const inFlight = useRef(false);

    const loadMore = (focusNew: boolean) => {
        if (!nextHref) {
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
            onFinish: () => {
                inFlight.current = false;
                setLoading(false);
            },
            onSuccess: () => {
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

        if (!target || !nextHref || !('IntersectionObserver' in window)) {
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
    }, [nextHref, loading]);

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

    return (
        <PublicLayout site={site} meta={meta} header="overlay">
            <div className="relative isolate">
                <div
                    aria-hidden="true"
                    className="absolute inset-x-0 top-0 -z-10 h-[clamp(26rem,55vw,52rem)] overflow-hidden"
                >
                    <SceneryImage
                        file="hero.svg"
                        loading="eager"
                        fetchPriority="high"
                        className="size-full object-cover object-top"
                    />
                    <div className="absolute inset-x-0 bottom-0 h-2/3 bg-linear-to-b from-transparent to-background" />
                </div>

                <div className="px-3 pt-24 pb-12 sm:px-10 sm:pt-32 lg:px-18 lg:pt-40">
                    <Panel asChild className="p-4 sm:p-8 lg:p-12">
                        <section
                            aria-labelledby="gallery-title"
                            className="flex flex-col gap-6 lg:gap-8"
                        >
                            <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between lg:gap-8">
                                <h1
                                    id="gallery-title"
                                    className="text-h1 lg:text-display"
                                >
                                    Gallery
                                </h1>
                                {filters.collections.length > 1 && (
                                    <FilterPills
                                        label="Collections"
                                        options={filters.collections}
                                        value={filters.collection ?? 'all'}
                                        className="lg:justify-end"
                                    />
                                )}
                            </div>
                            {filters.subjects.length > 1 && (
                                <FilterPills
                                    label="Subjects"
                                    options={filters.subjects}
                                    value={filters.subject ?? 'all'}
                                />
                            )}

                            <p
                                role="status"
                                className="text-small text-muted-foreground"
                            >
                                {status}
                            </p>

                            {earlierHref && (
                                <MoreLink href={earlierHref} plain>
                                    ← Earlier pieces
                                </MoreLink>
                            )}

                            {shown > 0 && (
                                <div
                                    ref={list}
                                    className="flex flex-col gap-3.5 lg:gap-7"
                                >
                                    {groups.map((group, index) => {
                                        const from =
                                            (firstPage + index - 1) *
                                                pagination.perPage +
                                            1;

                                        return (
                                            <MasonryGrid
                                                key={group[0].slug}
                                                aria-label={`Pieces ${from} to ${from + group.length - 1} of ${pagination.total}`}
                                            >
                                                {group.map(
                                                    (piece, position) => (
                                                        <ArtworkCard
                                                            key={piece.slug}
                                                            href={piece.href}
                                                            title={piece.title}
                                                            image={{
                                                                ...piece.image,
                                                                sizes: cardSizes,
                                                            }}
                                                            medium={
                                                                piece.medium
                                                            }
                                                            year={piece.year}
                                                            status={
                                                                piece.status
                                                            }
                                                            price={piece.price}
                                                            loading={
                                                                index === 0 &&
                                                                position < 3
                                                                    ? 'eager'
                                                                    : 'lazy'
                                                            }
                                                        />
                                                    ),
                                                )}
                                            </MasonryGrid>
                                        );
                                    })}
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
                        </section>
                    </Panel>
                </div>
            </div>
        </PublicLayout>
    );
}
