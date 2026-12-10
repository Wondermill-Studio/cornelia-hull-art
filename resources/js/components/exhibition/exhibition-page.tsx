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
    /** The page's name: its `h1`. */
    title: ReactNode;
    /** The `id` of that heading, which names the section. */
    titleId: string;
    /**
     * Beside the title (under it on a phone): the list's own controls,
     * such as its filters in an ExhibitionControls. Nothing when left out.
     */
    controls?: ReactNode;
    /** Under the title, in turn: a line of words, the grid, what follows it. */
    children: ReactNode;
};

/**
 * A page that exhibits things in a grid: the theme's scenery behind the
 * top of it and, over that, one frosted panel that holds the title, the
 * list's controls if it has any, and whatever the page puts under them
 * (ExhibitionStatus, ExhibitionGrid). The panel is the one part that
 * moves with the page's transition; the scenery stays.
 *
 * It knows nothing of what is exhibited: the page gives it words and
 * content, and keeps its own data, addresses and loading.
 */
export function ExhibitionPage({
    title,
    titleId,
    controls,
    children,
}: ExhibitionPageProps) {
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
                        aria-labelledby={titleId}
                        className="flex flex-col gap-6 lg:gap-8"
                    >
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
                            <h1 id={titleId} className="text-h1 lg:text-display">
                                {title}
                            </h1>
                            {controls}
                        </div>

                        {children}
                    </PageMotion>
                </Panel>
            </div>
        </div>
    );
}

type ExhibitionControlsProps = ComponentProps<'div'> & {
    /** The group's name: "Filter the gallery". */
    label: string;
};

/**
 * The controls of an exhibition's list, as one named group for
 * ExhibitionPage's `controls`: a row that wraps, at the end of the title's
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
