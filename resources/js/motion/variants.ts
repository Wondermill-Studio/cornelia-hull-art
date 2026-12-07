/*
 * Turns the two resolved halves of a transition into what Motion animates:
 * variants named `initial`, `enter` and `exit` (docs/motion.md). Token
 * names become numbers here, and reduced motion is applied here, last.
 */
import type { TargetAndTransition, Transition, Variants } from 'motion/react';
import type { MotionHalf, MotionPreset } from './presets';
import type { MotionTokens } from './tokens';

type Pose = Record<string, number>;

/** The labels every animated part of a page understands. */
export type PageVariants = Variants;

const travel = {
    up: [0, -1],
    down: [0, 1],
    left: [-1, 0],
    right: [1, 0],
} as const;

const rotation = { x: 'rotateX', y: 'rotateY', z: 'rotate' } as const;

const instant: Transition = { duration: 0 };

/** A part as it is laid out. */
const near: Pose = {
    opacity: 1,
    x: 0,
    y: 0,
    scale: 1,
    rotate: 0,
    rotateX: 0,
    rotateY: 0,
};

function scaleOf(scale: MotionHalf['scale'], tokens: MotionTokens): number {
    return typeof scale === 'number' ? scale : scale ? tokens.scale[scale] : 1;
}

function degrees(rotate: MotionHalf['rotate'], tokens: MotionTokens): number {
    if (rotate === 'turn') {
        return tokens.turn;
    }

    return rotate === '-turn' ? -tokens.turn : (rotate ?? 0);
}

/** What stays the same from the far state to the near one. */
function frame(half: MotionHalf): Pose {
    return {
        originX: half.origin?.x ?? 0.5,
        originY: half.origin?.y ?? 0.5,
    };
}

/**
 * Motion's `transformTemplate` for a part that may turn in depth: puts the
 * viewer at the half's distance while the part is turned, and leaves no
 * transform at all once it lies flat. (Motion's own `transformPerspective`
 * would stay on the element afterwards, and a transform at rest changes
 * how the page inside it is laid out and stacked.)
 */
export function perspectiveTemplate(
    half: MotionHalf,
    tokens: MotionTokens,
): (transform: unknown, generated: string) => string {
    const distance = half.perspective ?? tokens.perspective;

    return (_, generated) => {
        if (!generated) {
            return 'none';
        }

        return /rotate[XY]/.test(generated)
            ? `perspective(${distance}px) ${generated}`
            : generated;
    };
}

/**
 * The far state of a half: where an arriving part starts (behind its
 * direction of travel) and where a leaving part ends (ahead of it).
 */
function far(
    half: MotionHalf,
    tokens: MotionTokens,
    phase: 'enter' | 'exit',
): Pose {
    const distance =
        typeof half.distance === 'number'
            ? half.distance
            : half.distance
              ? tokens.distance[half.distance]
              : 0;
    const [x, y] = travel[half.direction ?? 'up'];
    const side = phase === 'enter' ? -1 : 1;

    return {
        ...near,
        opacity: half.opacity ?? 0,
        x: x * distance * side,
        y: y * distance * side,
        scale: scaleOf(half.scale, tokens),
        [rotation[half.axis ?? 'y']]: degrees(half.rotate, tokens),
        ...frame(half),
    };
}

function timing(
    half: MotionHalf,
    tokens: MotionTokens,
    order: number,
    wait: number,
): Transition {
    const delay =
        wait + (half.delay ?? 0) + order * (half.stagger ?? tokens.stagger);
    const duration =
        typeof half.duration === 'number'
            ? half.duration
            : tokens.duration[half.duration ?? 'base'];
    const ease =
        typeof half.easing === 'string' || half.easing === undefined
            ? tokens.ease[half.easing ?? 'standard']
            : half.easing;
    const fixed = { originX: instant, originY: instant };

    if (half.spring) {
        const spring = half.spring === true ? {} : half.spring;

        return {
            type: 'spring',
            stiffness: spring.stiffness ?? tokens.spring.stiffness,
            damping: spring.damping ?? tokens.spring.damping,
            mass: spring.mass ?? 1,
            delay,
            // A spring may pass its mark; opacity should not.
            opacity: { duration, ease: [...tokens.ease.standard], delay },
            ...fixed,
        };
    }

    return { duration, ease: [...ease], delay, ...fixed };
}

/** Nothing moves and nothing waits: the reduced-motion form of anything. */
const still: PageVariants = {
    initial: near,
    enter: { ...near, transition: instant },
    exit: { ...near, transition: instant },
};

export type VariantOptions = {
    /** The visitor asked for reduced motion: overrides everything else. */
    reduced: boolean;
    /** Seconds the page being left needs before this one may arrive. */
    wait?: number;
};

/**
 * Variants for a page or a part of one. A part's `custom` prop is its
 * place in the order of arrival (0 first); each place adds one stagger.
 */
export function buildVariants(
    halves: MotionPreset,
    tokens: MotionTokens,
    { reduced, wait = 0 }: VariantOptions,
): PageVariants {
    if (reduced) {
        return still;
    }

    const { enter, exit } = halves;
    const arrivalWait = enter.wait === false ? 0 : wait;

    return {
        initial: far(enter, tokens, 'enter'),
        enter: (order: number = 0): TargetAndTransition => ({
            ...near,
            ...frame(enter),
            transition: timing(enter, tokens, order, arrivalWait),
        }),
        exit: (order: number = 0): TargetAndTransition => ({
            ...far(exit, tokens, 'exit'),
            transition: timing(exit, tokens, order, 0),
        }),
    };
}

/**
 * Where a page's scenery rests: its size and how far it is raised. Plain
 * numbers, not tokens: this is how the page is drawn at rest, so the
 * server (which cannot read the stylesheet) must be able to draw it too.
 */
export type SceneRest = {
    /** A factor. 1 when left out. */
    scale?: number;
    /** Pixels down (negative: up). 0 when left out. */
    y?: number;
};

type SceneOptions = VariantOptions & {
    /** The scenery of the page being left, if it had any. */
    from: SceneRest | null;
    /** For scenery that is leaving: the scenery of the page arriving. */
    to: SceneRest | null;
    /** The seconds the leaving page's content takes to go. */
    exit: MotionHalf;
};

/**
 * Variants for a page's scenery (`PageScenery`), so that it seems to stay
 * while pages change over it.
 *
 * Between two pages with scenery, the arriving scenery starts where the
 * leaving one rests, fully there, and both settle to the new resting place
 * while the leaving one fades from in front of it. Arriving after a page
 * without scenery it fades in; leaving for one, it fades out with the
 * page.
 */
export function buildSceneryVariants(
    rest: SceneRest,
    tokens: MotionTokens,
    { reduced, wait = 0, from, to, exit }: SceneOptions,
): PageVariants {
    const pose = (place: SceneRest, opacity: number): Pose => ({
        opacity,
        scale: place.scale ?? 1,
        y: place.y ?? 0,
    });

    if (reduced) {
        return {
            initial: pose(rest, 1),
            enter: { ...pose(rest, 1), transition: instant },
            exit: { ...pose(rest, 1), transition: instant },
        };
    }

    const settle: Transition = {
        duration: tokens.duration.slower,
        ease: [...tokens.ease.enter],
    };

    return {
        initial: from ? pose(from, 1) : pose(rest, 0),
        enter: {
            ...pose(rest, 1),
            transition: from ? settle : { ...settle, delay: wait },
        },
        exit: to
            ? {
                  ...pose(to, 0),
                  transition: {
                      ...settle,
                      opacity: {
                          duration: tokens.duration.slower,
                          ease: [...tokens.ease.standard],
                      },
                  },
              }
            : { ...pose(rest, 0), transition: timing(exit, tokens, 0, 0) },
    };
}
