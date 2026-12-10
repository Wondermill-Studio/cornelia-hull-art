import type { ComponentProps, ReactNode } from 'react';
import { Panel } from '@/components/site/panel';
import { SceneryStage } from '@/components/site/scenery-stage';
import type { PublicPageConfig } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import { PageMotion, PageScenery } from '@/motion';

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

type ExhibitionPageProps = {
    /** The `id` of the page's heading (ExhibitionHeader): it names the section. */
    titleId: string;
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
 * ExhibitionStatus, ExhibitionGrid). The panel is the one part that moves
 * with the page's transition; the scenery stays.
 *
 * It knows nothing of what is exhibited: the page gives it words and
 * content, and keeps its own data, addresses and loading.
 */
export function ExhibitionPage({ titleId, children }: ExhibitionPageProps) {
    return (
        // Never shorter than the scenery and the fade under it (11rem,
        // SceneryStage), so that a short exhibition does not end, and the
        // footer begin, part of the way down the fade.
        <div className="relative isolate min-h-[calc(clamp(34rem,54vw,56rem)+11rem)] overflow-x-clip">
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
 * live `status`, so a change of it is announced. It is also the
 * exhibition's empty state: with nothing to show, the page says so here
 * and draws no grid.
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
