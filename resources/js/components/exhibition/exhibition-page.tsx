import type { ComponentProps, ReactNode } from 'react';
import { Panel } from '@/components/site/panel';
import { SceneryStage } from '@/components/site/scenery-stage';
import { MoreLink } from '@/components/site/site-link';
import type { PublicPageConfig } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import {
    PageMotion,
    PageScenery,
    useArrivedEarlier,
    useIsLeavingPage,
} from '@/motion';

/**
 * What an exhibition page says to the layout around it
 * (`Page.layout = publicPage(exhibitionLayout)`): the header lies over the
 * scenery, which stays while the panel rises over it, a little larger and
 * higher than on the home page, as on the approved boards
 * (docs/motion.md).
 */
export const exhibitionLayout: PublicPageConfig = {
    header: 'overlay',
    scenery: { scale: 1.035, y: -18 },
    transition: { preset: 'rise', scope: 'parts' },
};

/**
 * How many things an exhibition may show and still be sparse: below `sm`,
 * from `sm`, and from `lg`.
 */
type SparseUpTo = { phone: number; tablet: number; desktop: number };

/**
 * Six or fewer, at every width: the owner's threshold (`D-258`), for the
 * gallery and made to order alike. Seven or more keep the painting.
 */
const sixOrFewer: SparseUpTo = { phone: 6, tablet: 6, desktop: 6 };

type ExhibitionPageProps = {
    /** The `id` of the page's heading (ExhibitionHeader): it names the section. */
    titleId: string;
    /**
     * How many things the page shows now: the tiles in its grid, 0 with
     * nothing to show. Given it, the page says when it is sparse (below),
     * so that the footer can put its painting away. Left out, the page
     * says nothing and the footer is as the layout has it.
     */
    count?: number;
    /**
     * With this many things or fewer the exhibition is sparse: on a
     * phone, on a tablet, and wider (below). Six at each unless the page
     * says otherwise; `false` never.
     */
    sparseUpTo?: SparseUpTo | false;
    /**
     * In turn, down the panel: the heading (ExhibitionHeader), a line of
     * words, the grid, what follows it.
     */
    children: ReactNode;
};

/**
 * A page that exhibits things in a grid: the theme's scenery behind the
 * top of it and, over that, one frosted panel that holds whatever the
 * page puts in it, one thing under another (ExhibitionHeader,
 * ExhibitionStatus, ExhibitionGrid, or ExhibitionEmpty when it has
 * nothing at all). The panel is the one part that moves
 * with the page's transition; the scenery stays.
 *
 * It knows nothing of what is exhibited: the page gives it words and
 * content, and keeps its own data, addresses and loading.
 *
 * A sparse exhibition. With a handful of things the page ends soon after
 * the scenery at its head does, and the footer's own painting would begin
 * not far under it: two shorelines, one close over the other. So the page
 * says how much it shows (`count`), and is marked `data-exhibition-sparse`
 * with the widths at which that is few enough (`phone`, `tablet`,
 * `desktop`: `sparseUpTo`, six or fewer at each). The footer reads the
 * mark and, at those widths, shows its links and the theme dot without
 * its painting (SiteFooter and the `sparse-exhibition` variant in
 * app.css; nothing is measured). The mark follows what is shown, so a
 * filter that leaves six pieces puts the painting away and clearing it
 * brings the painting back; `data-exhibition-changed` then lets the footer
 * move gradually, which it does not do for a page that only arrives.
 */
export function ExhibitionPage({
    titleId,
    count,
    sparseUpTo = sixOrFewer,
    children,
}: ExhibitionPageProps) {
    // Only the page of the address speaks: one on its way out leaves the
    // footer to the page taking its place.
    const leaving = useIsLeavingPage();
    // Shown again with other things in it (a filter makes the page anew
    // inside the frame that had already arrived), not arriving with its
    // page: only then may the footer move gradually.
    const changed = useArrivedEarlier();

    const sparse =
        leaving || count === undefined || sparseUpTo === false
            ? ''
            : (['phone', 'tablet', 'desktop'] as const)
                  .filter((width) => count <= sparseUpTo[width])
                  .join(' ');

    return (
        // Never shorter than the scenery and the fade under it (11rem,
        // SceneryStage), so that a short exhibition does not end, and the
        // footer begin, part of the way down the fade.
        <div
            data-exhibition-sparse={sparse || undefined}
            data-exhibition-changed={changed && !leaving ? '' : undefined}
            className="relative isolate min-h-[calc(clamp(34rem,54vw,56rem)+11rem)] overflow-x-clip"
        >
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
                        aria-labelledby={titleId}
                        className="flex flex-col gap-6 lg:gap-8"
                    >
                        {children}
                    </PageMotion>
                </Panel>
            </div>
        </div>
    );
}

type ExhibitionHeaderProps = {
    /** The page's name: its `h1`. */
    title: ReactNode;
    /** The heading's `id`: the `titleId` given to ExhibitionPage. */
    id: string;
    /**
     * Beside the title (under it on a phone): the list's own controls,
     * such as its filters in an ExhibitionControls. Nothing when left out.
     */
    controls?: ReactNode;
};

/**
 * The head of an exhibition: its title, large, and the list's controls at
 * the end of the same line if it has any. The first thing in an
 * ExhibitionPage.
 */
export function ExhibitionHeader({
    title,
    id,
    controls,
}: ExhibitionHeaderProps) {
    return (
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
            <h1 id={id} className="text-h1 lg:text-display">
                {title}
            </h1>
            {controls}
        </div>
    );
}

type ExhibitionControlsProps = ComponentProps<'div'> & {
    /** The group's name: "Filter the gallery". */
    label: string;
};

/**
 * The controls of an exhibition's list, as one named group for
 * ExhibitionHeader's `controls`: a row that wraps, at the end of the title's
 * line from `sm` up. What the controls are is the page's own (the
 * gallery's are FilterMenus).
 */
export function ExhibitionControls({
    label,
    className,
    ...props
}: ExhibitionControlsProps) {
    return (
        <div
            role="group"
            aria-label={label}
            className={cn(
                'flex flex-wrap items-center gap-2 sm:justify-end',
                className,
            )}
            {...props}
        />
    );
}

type ExhibitionStatusProps = {
    /** What is shown, in a few words: "24 pieces", or that there is nothing. */
    children: ReactNode;
    /** Beside the words: a link that changes what is shown ("Clear filters"). */
    action?: ReactNode;
};

/**
 * The quiet line under an exhibition's title that says what is shown; a
 * live `status`, so a change of it is announced. When a choice leaves
 * nothing to show, the page says so here and draws no grid ("No pieces
 * match this choice"); an exhibition with nothing in it at all says so
 * with ExhibitionEmpty instead.
 */
export function ExhibitionStatus({ children, action }: ExhibitionStatusProps) {
    return (
        <div className="flex flex-wrap items-baseline gap-x-4 gap-y-1">
            <p role="status" className="text-small text-muted-foreground">
                {children}
            </p>
            {action}
        </div>
    );
}

type ExhibitionEmptyProps = {
    /** That there is nothing here, in one sentence of the page's own. */
    children: ReactNode;
    /** Where else to go: one or two links, the page's own words. None when left out. */
    links?: { label: string; href: string }[];
};

/**
 * An exhibition with nothing in it at all: one sentence, as large as a
 * page's opening words, and under it one or two quiet links to somewhere
 * that has something. In place of the status line and the grid, after
 * the page's heading and whatever it says of itself.
 *
 * Words only: no picture and no sign. It keeps some room under it, so
 * the panel is not a strip across the scenery; the page marks itself
 * sparse as it does with a handful (`count={0}`), so the footer puts
 * its painting away.
 *
 * The sentence is a `status`, as ExhibitionStatus is: it is what the
 * page has to say of what it shows.
 */
export function ExhibitionEmpty({
    children,
    links = [],
}: ExhibitionEmptyProps) {
    return (
        <div
            data-test="exhibition-empty"
            className="flex min-h-[clamp(9rem,18vw,16rem)] flex-col gap-4 border-t border-border pt-6 lg:pt-8"
        >
            <p role="status" className="max-w-[34rem] text-lead text-pretty">
                {children}
            </p>
            {links.length > 0 && (
                <ul className="flex flex-wrap gap-x-8 gap-y-3">
                    {links.map((link) => (
                        <li key={link.href}>
                            <MoreLink href={link.href}>{link.label}</MoreLink>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
