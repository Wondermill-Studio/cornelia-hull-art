import { usePage } from '@inertiajs/react';
import {
    AnimatePresence,
    LazyMotion,
    useIsPresent,
    useReducedMotion,
} from 'motion/react';
import {
    article as MotionArticle,
    div as MotionDiv,
    section as MotionSection,
} from 'motion/react-m';
import {
    Component,
    createContext,
    createRef,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { ComponentProps, ReactNode } from 'react';
import { halfSeconds, mergeHalf, resolveTransition } from './presets';
import type { MotionHalf, MotionPreset, PageTransitionConfig } from './presets';
import { loadMotionFeatures, useMotionReady } from './ready';
import { useMotionTokens } from './tokens';
import type { MotionTokens } from './tokens';
import {
    buildSceneryVariants,
    buildVariants,
    perspectiveTemplate,
} from './variants';
import type { PageVariants, SceneRest } from './variants';

/*
 * Transitions between the pages of the public site (docs/motion.md).
 *
 * `PageTransition` sits in the persistent public layout, inside <main>,
 * around the page Inertia gives it. When the visitor moves to another
 * page, the page being left stays for its `exit` and the new one plays its
 * `enter`; the header and footer around them never move.
 *
 * How the two pages share the screen: the new page takes its place in the
 * document at once, so the document's height, the footer and the scroll
 * position Inertia sets (the top, or the remembered place on Back) are
 * right from the first frame. The page being left is lifted out of the
 * document and held exactly where the visitor saw it (`ExitPin`), inert,
 * until it has gone.
 */

/** What one page on screen knows about its own transition. */
type Frame = {
    halves: MotionPreset;
    scope: 'page' | 'parts';
    tokens: MotionTokens;
    reduced: boolean;
    /** Seconds the page before it needs to leave. */
    wait: number;
    /** This page's scenery, and that of the page before it. */
    scenery: SceneRest | null;
    sceneryFrom: SceneRest | null;
    /** Whether the page has already arrived (see useArrivedEarlier). */
    hasArrived: () => boolean;
};

const FrameContext = createContext<Frame | null>(null);

/** The scenery of the page now arriving, for the scenery that is leaving. */
const ArrivingSceneryContext = createContext<SceneRest | null>(null);

/*
 * Named one by one, not looked up on the module: the bundler can then
 * leave out every other element the library offers.
 */
const moving = {
    div: MotionDiv,
    section: MotionSection,
    article: MotionArticle,
};

/** Parts in a `parts` page only carry the labels down to their children. */
const labels: PageVariants = { initial: {}, enter: {}, exit: {} };

type Snapshot = { top: number; left: number; width: number; height: number };

/**
 * Holds a page that is leaving exactly where it was on the screen, out of
 * the document's flow and out of reach of pointer, keyboard and screen
 * reader, from the moment it starts to leave. Its place is read before the
 * new page is put into the document (getSnapshotBeforeUpdate), which is
 * why this is a class.
 */
class ExitPin extends Component<{
    present: boolean;
    identity: string;
    children: ReactNode;
}> {
    private element = createRef<HTMLDivElement>();

    getSnapshotBeforeUpdate(previous: { present: boolean }): Snapshot | null {
        const element = this.element.current;

        if (!previous.present || this.props.present || !element) {
            return null;
        }

        const { top, left, width, height } = element.getBoundingClientRect();

        return { top, left, width, height };
    }

    componentDidUpdate(
        _props: unknown,
        _state: unknown,
        snapshot: Snapshot | null,
    ) {
        const element = this.element.current;

        if (!snapshot || !element) {
            return;
        }

        element.inert = true;
        element.setAttribute('aria-hidden', 'true');
        element.dataset.leaving = '';
        Object.assign(element.style, {
            position: 'fixed',
            top: `${snapshot.top}px`,
            left: `${snapshot.left}px`,
            width: `${snapshot.width}px`,
            height: `${snapshot.height}px`,
            pointerEvents: 'none',
        });
    }

    render() {
        return (
            <div
                ref={this.element}
                // The component only, never the address: a "not found"
                // page must be the same whatever address was asked for.
                data-page-frame={this.props.identity.split(' ')[0]}
                // Above the page arriving, below the site header.
                className="z-10"
            >
                {this.props.children}
            </div>
        );
    }
}

type PageFrameProps = Omit<Frame, 'hasArrived'> & {
    identity: string;
    children: ReactNode;
};

/** One page on the screen: arriving, there, or leaving. */
function PageFrame({ identity, children, ...own }: PageFrameProps) {
    const present = useIsPresent();
    const arrived = useRef(false);
    const { halves, scope, tokens, reduced, wait, scenery, sceneryFrom } = own;

    useEffect(() => {
        arrived.current = true;
    }, []);

    const frame = useMemo<Frame>(
        () => ({
            halves,
            scope,
            tokens,
            reduced,
            wait,
            scenery,
            sceneryFrom,
            hasArrived: () => arrived.current,
        }),
        [halves, scope, tokens, reduced, wait, scenery, sceneryFrom],
    );
    const variants = useMemo(
        () =>
            scope === 'parts'
                ? labels
                : buildVariants(halves, tokens, { reduced, wait }),
        [halves, scope, tokens, reduced, wait],
    );

    return (
        <ExitPin present={present} identity={identity}>
            <FrameContext.Provider value={frame}>
                <MotionDiv
                    variants={variants}
                    initial="initial"
                    animate="enter"
                    exit="exit"
                    transformTemplate={perspectiveTemplate(
                        present ? halves.enter : halves.exit,
                        tokens,
                    )}
                >
                    {children}
                </MotionDiv>
            </FrameContext.Provider>
        </ExitPin>
    );
}

/** The path of a page's address, without its query string or fragment. */
function pathOf(url: string): string {
    return url.split(/[?#]/)[0] || '/';
}

type PageTransitionProps = {
    /** The page's choice; the default preset when left out. */
    transition?: PageTransitionConfig;
    /** Where the page's scenery rests, if it has scenery (PageScenery). */
    scenery?: SceneRest;
    children: ReactNode;
};

type Visit = {
    identity: string;
    /** Transitions begun so far; also tells apart two visits to one page. */
    count: number;
    halves: MotionPreset;
    scope: 'page' | 'parts';
    scenery: SceneRest | null;
    sceneryFrom: SceneRest | null;
    wait: number;
};

/**
 * Plays the transition between public pages.
 *
 * A page is told apart by its component and the path of its address. A
 * visit that keeps both (a gallery filter, another batch of pieces, a form
 * coming back with errors) is the same page with new data: it is shown at
 * once and no transition plays. The first page of a visit to the site is
 * shown as it is, without an entrance.
 */
export function PageTransition({
    transition,
    scenery,
    children,
}: PageTransitionProps) {
    const page = usePage();
    const identity = `${page.component} ${pathOf(page.url)}`;
    const theme = page.props.theme.slug;
    const reduced = useReducedMotion() ?? false;
    // Without the animation code (not here yet, or never coming) every
    // page is built as for reduced motion: whole, at once (./ready.ts).
    const still = reduced || !useMotionReady();
    const tokens = useMotionTokens();
    const [visit, setVisit] = useState<Visit>(() => ({
        identity,
        count: 0,
        halves: resolveTransition(transition, theme),
        scope: transition?.scope ?? 'page',
        scenery: scenery ?? null,
        sceneryFrom: null,
        wait: 0,
    }));

    // Another page: note what it chose and what it follows. (State set
    // while rendering: React starts this render again with it.)
    if (visit.identity !== identity) {
        setVisit({
            identity,
            count: visit.count + 1,
            halves: resolveTransition(transition, theme),
            scope: transition?.scope ?? 'page',
            scenery: scenery ?? null,
            sceneryFrom: visit.scenery,
            wait: halfSeconds(visit.halves.exit, tokens),
        });
    }

    // Focus that was in the page being left (now out of reach) goes to
    // <main>, so the keyboard and a screen reader go on from the top of
    // the new page. Focus in the header or footer stays where it is.
    const holder = useRef<HTMLDivElement>(null);
    const count = visit.count;

    useEffect(() => {
        const active = document.activeElement;

        if (
            count > 0 &&
            (!active || active === document.body || active.closest('[inert]'))
        ) {
            holder.current?.closest('main')?.focus({ preventScroll: true });
        }
    }, [count]);

    const frame = (
        <PageFrame
            key={visit.count}
            identity={visit.identity}
            halves={visit.halves}
            scope={visit.scope}
            tokens={tokens}
            reduced={still}
            wait={visit.wait}
            scenery={visit.scenery}
            sceneryFrom={visit.sceneryFrom}
        >
            {children}
        </PageFrame>
    );

    return (
        <ArrivingSceneryContext.Provider value={visit.scenery}>
            <LazyMotion features={loadMotionFeatures} strict>
                {/* The number of transitions begun since the site loaded. */}
                <div ref={holder} data-page-transitions={visit.count}>
                    {/*
                     * With reduced motion no page is kept to leave: the
                     * new one replaces the old in the same frame. (So it
                     * is without the animation code: a page with nothing
                     * to animate its exit is removed at once.)
                     */}
                    {reduced ? (
                        frame
                    ) : (
                        <AnimatePresence initial={false}>
                            {frame}
                        </AnimatePresence>
                    )}
                </div>
            </LazyMotion>
        </ArrivingSceneryContext.Provider>
    );
}

/**
 * Whether the page this component is in is being left: still on the screen
 * for its exit, but no longer the page of the address. Such a page is out
 * of reach of pointer and keyboard, yet its own scripts still run (an
 * observer, a timer, a request coming back). Anything in a page that
 * starts an Inertia visit by itself must not do so while this is true: the
 * visit would be applied to the page that has taken its place.
 */
export function useIsLeavingPage(): boolean {
    return !useIsPresent();
}

/**
 * Whether the page had already arrived when this component was first
 * shown: true for something that appears through a later update (a gallery
 * filter, more pieces), false for what arrives with the page. For a small
 * motion of its own that must not play on top of the page's entrance.
 */
export function useArrivedEarlier(): boolean {
    const frame = useContext(FrameContext);
    const [earlier] = useState(() => frame?.hasArrived() ?? false);

    return earlier;
}

type PageMotionProps = Omit<
    ComponentProps<'div'>,
    // Motion gives these handlers another meaning.
    'onAnimationStart' | 'onDrag' | 'onDragStart' | 'onDragEnd'
> & {
    /** The element to render: a block by default. */
    as?: 'div' | 'section' | 'article';
    /** Its turn among the parts of the page: 0 first. */
    order?: number;
    /** This part's own overrides of the page's arriving half. */
    enter?: MotionHalf;
    /** This part's own overrides of the page's leaving half. */
    exit?: MotionHalf;
};

/**
 * A part of a `parts` page that arrives and leaves with the page's
 * transition, in its turn, with its own overrides if it has any. Pass
 * `enter` and `exit` objects that keep their identity (constants).
 *
 * A frosted panel must be a part itself (`<Panel asChild><PageMotion
 * as="section">`), not sit inside one: the blur behind it is lost while
 * anything around it is partly transparent.
 *
 * Outside a page transition, and in a page that moves as one, it is a
 * plain element.
 */
export function PageMotion({
    as = 'div',
    order = 0,
    enter,
    exit,
    children,
    ...props
}: PageMotionProps) {
    const frame = useContext(FrameContext);
    const present = useIsPresent();
    const earlier = useArrivedEarlier();
    const parts = frame?.scope === 'parts' ? frame : null;
    const halves = useMemo(
        () =>
            parts && {
                enter: mergeHalf(parts.halves.enter, enter),
                exit: mergeHalf(parts.halves.exit, exit),
            },
        [parts, enter, exit],
    );
    const variants = useMemo(
        () =>
            parts &&
            halves &&
            buildVariants(halves, parts.tokens, {
                reduced: parts.reduced,
                wait: parts.wait,
            }),
        [parts, halves],
    );

    if (!parts || !halves || !variants) {
        const Plain = as;

        return <Plain {...props}>{children}</Plain>;
    }

    const Moving = moving[as];

    return (
        <Moving
            {...props}
            variants={variants}
            custom={order}
            // Appearing in a page that is already there: no entrance.
            initial={earlier ? false : undefined}
            transformTemplate={perspectiveTemplate(
                present ? halves.enter : halves.exit,
                parts.tokens,
            )}
        >
            {children}
        </Moving>
    );
}

/**
 * The scenery of a `parts` page whose layout names its resting place
 * (`scenery` in publicPage). It stays while pages with scenery change over
 * it, and fades with the page otherwise (buildSceneryVariants).
 */
export function PageScenery({
    className,
    children,
}: {
    className?: string;
    children: ReactNode;
}) {
    const frame = useContext(FrameContext);
    const arriving = useContext(ArrivingSceneryContext);
    const present = useIsPresent();
    const earlier = useArrivedEarlier();
    const scene = frame?.scope === 'parts' && frame.scenery ? frame : null;
    const to = present ? null : arriving;
    const variants = useMemo(
        () =>
            scene?.scenery &&
            buildSceneryVariants(scene.scenery, scene.tokens, {
                reduced: scene.reduced,
                wait: scene.wait,
                from: scene.sceneryFrom,
                to,
                exit: scene.halves.exit,
            }),
        [scene, to],
    );

    if (!variants) {
        return <div className={className}>{children}</div>;
    }

    return (
        <MotionDiv
            className={className}
            variants={variants}
            initial={earlier ? false : undefined}
        >
            {children}
        </MotionDiv>
    );
}
