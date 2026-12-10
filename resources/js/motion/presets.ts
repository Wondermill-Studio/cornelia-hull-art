/*
 * The motion vocabulary (docs/motion.md): what one half of a transition
 * can say, the defaults, the named presets, and how a page's choice is
 * worked out.
 *
 * Inheritance, each layer overriding single properties of the one before:
 *
 *   global defaults → theme overrides → named preset → page or component
 *
 * It is a plain merge of small objects. Reduced motion is not a layer
 * here: it is applied last, when the result is turned into an animation
 * (variants.ts), and no setting can override it.
 */
import type {
    CubicBezier,
    DistanceName,
    DurationName,
    EaseName,
    MotionTokens,
    ScaleName,
} from './tokens';

/** The way something travels: `up` arrives from below, or leaves upward. */
export type Direction = 'up' | 'down' | 'left' | 'right';

export type SpringSettings = {
    stiffness?: number;
    damping?: number;
    mass?: number;
};

/**
 * One half of a transition: arriving (`enter`) or leaving (`exit`). Every
 * property is optional; what is left out comes from the layer below.
 *
 * `opacity`, `scale`, `rotate` and the travel describe the far state: where
 * an arriving part starts and where a leaving part ends. The near state is
 * always the part as it is laid out.
 */
export type MotionHalf = {
    /** A duration token, or seconds. */
    duration?: DurationName | number;
    /** An easing token, or the four numbers of a cubic Bézier. */
    easing?: EaseName | CubicBezier;
    /** Seconds before this half starts. */
    delay?: number;
    /**
     * Seconds between the parts of a page that take turns (`order` on
     * `PageMotion`). The `--motion-stagger` token when left out.
     */
    stagger?: number;
    /**
     * Arriving only: start once the page being left has gone (the
     * default), or at the same moment (`false`).
     */
    wait?: boolean;
    direction?: Direction;
    /** A distance token, or pixels. */
    distance?: DistanceName | number;
    opacity?: number;
    /** A scale token, or a factor. */
    scale?: ScaleName | number;
    /**
     * Degrees about `axis`: a number, or the `--motion-rotate-turn` token
     * one way (`turn`) or the other (`-turn`).
     */
    rotate?: number | 'turn' | '-turn';
    axis?: 'x' | 'y' | 'z';
    /** Pixels to the viewer; the `--motion-perspective` token if left out. */
    perspective?: number;
    /** What it turns or grows about, each from 0 to 1. Centre by default. */
    origin?: { x: number; y: number };
    /**
     * Move on a spring instead of a duration and easing: `true` for the
     * token spring, or its settings. Opacity keeps the duration.
     */
    spring?: SpringSettings | boolean;
};

export type MotionPreset = { enter: MotionHalf; exit: MotionHalf };

/** Where every half starts from: a plain fade, nothing else. */
export const motionDefaults: MotionPreset = {
    enter: {
        duration: 'slow',
        easing: 'enter',
        delay: 0,
        wait: true,
        direction: 'up',
        distance: 0,
        opacity: 0,
        scale: 1,
        rotate: 0,
        axis: 'y',
        origin: { x: 0.5, y: 0.5 },
        spring: false,
    },
    exit: {
        duration: 'base',
        easing: 'exit',
        delay: 0,
        direction: 'up',
        distance: 0,
        opacity: 0,
        scale: 1,
        rotate: 0,
        axis: 'y',
        origin: { x: 0.5, y: 0.5 },
        spring: false,
    },
};

/**
 * A theme's own motion, by theme slug. Empty: the three themes share one
 * identity for now (D-137). A theme changes timing and distances by
 * setting `--motion-*` tokens in its stylesheet; this is for the rest,
 * e.g. `'blue-hour': { enter: { direction: 'down' } }`.
 */
export const themeMotion: Partial<Record<string, Partial<MotionPreset>>> = {};

/** The named presets. Each says only how it differs from the defaults. */
export const motionPresets = {
    /** Fades out, then in. */
    fade: { enter: {}, exit: {} },
    /** The default: fades out, then fades in with a slight rise. */
    'fade-rise': {
        enter: { distance: 'md' },
        exit: {},
    },
    /** The gallery: rises from below as it fades in; sinks as it leaves. */
    rise: {
        enter: { distance: 'xl', duration: 'slower' },
        exit: { direction: 'down', distance: 'lg' },
    },
    /** Turns into view from the left, like a pane of a View-Master. */
    'turn-left': {
        enter: {
            rotate: '-turn',
            origin: { x: 0, y: 0.5 },
            direction: 'right',
            distance: 'lg',
            duration: 'slower',
        },
        exit: {
            rotate: '-turn',
            origin: { x: 0, y: 0.5 },
            direction: 'left',
            distance: 'md',
        },
    },
    /** The same from the right (the commission request, when it exists). */
    'turn-right': {
        enter: {
            rotate: 'turn',
            origin: { x: 1, y: 0.5 },
            direction: 'left',
            distance: 'lg',
            duration: 'slower',
        },
        exit: {
            rotate: 'turn',
            origin: { x: 1, y: 0.5 },
            direction: 'right',
            distance: 'md',
        },
    },
    /** A piece: grows a little into place, its parts one after another. */
    reveal: {
        enter: { scale: 'reveal' },
        exit: { scale: 'subtle' },
    },
    /** No transition at all. */
    none: {
        enter: { duration: 0, opacity: 1, wait: false },
        exit: { duration: 0, opacity: 1 },
    },
} as const satisfies Record<string, MotionPreset>;

/**
 * A gesture-driven reveal: one photograph swept in over another, its soft
 * edge following a drag and settling when the drag is let go (a gallery
 * tile's photographs, tile-photos.tsx). Not a page transition, so it is
 * not a preset; it is here so that its numbers are with the rest of the
 * motion vocabulary and take their timing from the same tokens.
 */
export type PhotoReveal = {
    /** The width of the feathered edge, as a part of the frame's width. */
    softness: number;
    /** How far across the frame a drag must go to be kept, from 0 to 1. */
    threshold: number;
    /**
     * A drag let go at this speed or more, in pixels a millisecond, is
     * kept however short it was; let go at this speed the other way, it
     * is undone however long.
     */
    flick: number;
    /** A whole sweep, edge to edge: a duration token, or seconds. */
    duration: DurationName | number;
    /**
     * The least part of `duration` a settle takes, however little of the
     * frame is left to cross, so that a short way is not a jump.
     */
    least: number;
    /** An easing token, or the four numbers of a cubic Bézier. */
    easing: EaseName | CubicBezier;
    /**
     * A photograph that arrives after the drag began catches up with the
     * finger over this long: a duration token, or seconds.
     */
    catchUp: DurationName | number;
};

export const photoReveal: PhotoReveal = {
    softness: 0.3,
    threshold: 0.3,
    flick: 0.5,
    duration: 'slow',
    least: 0.5,
    easing: 'enter',
    catchUp: 'fast',
};

export type PresetName = keyof typeof motionPresets;

export const presetNames = Object.keys(motionPresets) as PresetName[];

export const defaultPreset: PresetName = 'fade-rise';

/** A preset by name, or a preset with some of its properties replaced. */
export type HalfChoice = PresetName | (MotionHalf & { preset?: PresetName });

/**
 * What a page says about its transition. Arriving and leaving are chosen
 * separately; either may be left out.
 *
 *     { preset: 'rise' }
 *     { enter: 'rise', exit: 'fade' }
 *     { preset: 'rise', enter: { distance: 'lg', delay: 0.1 } }
 *     { enter: { preset: 'turn-left', rotate: 8, spring: true } }
 */
export type PageTransitionConfig = {
    /** For both halves, unless a half names its own. */
    preset?: PresetName;
    enter?: HalfChoice;
    exit?: HalfChoice;
    /**
     * `page` (default): the page moves as one. `parts`: the page marks
     * what moves with `PageMotion` and `PageScenery`, so that parts can
     * take turns and scenery can stay.
     */
    scope?: 'page' | 'parts';
    /**
     * Pages of one component that name the same group are one page to the
     * transition, whatever their addresses: going from one to another
     * plays no transition and keeps the page in place (the steps of one
     * form, each with its own address). Without it, a page is told apart
     * by the path of its address.
     */
    group?: string;
};

function resolveHalf(
    half: 'enter' | 'exit',
    config: PageTransitionConfig,
    theme?: string,
): MotionHalf {
    const choice = config[half];
    const { preset, ...overrides } =
        typeof choice === 'string' ? { preset: choice } : (choice ?? {});
    const named: MotionPreset =
        motionPresets[preset ?? config.preset ?? defaultPreset];

    return {
        ...motionDefaults[half],
        ...(theme ? themeMotion[theme]?.[half] : undefined),
        ...named[half],
        ...overrides,
    };
}

/**
 * Both halves of a page's transition with every layer applied, still in
 * token names. `mergeHalf` adds a component's own overrides on top.
 */
export function resolveTransition(
    config: PageTransitionConfig = {},
    theme?: string,
): MotionPreset {
    return {
        enter: resolveHalf('enter', config, theme),
        exit: resolveHalf('exit', config, theme),
    };
}

export function mergeHalf(
    half: MotionHalf,
    overrides?: MotionHalf,
): MotionHalf {
    return overrides ? { ...half, ...overrides } : half;
}

/** The seconds a half takes, from its start to its end, by the clock. */
export function halfSeconds(half: MotionHalf, tokens: MotionTokens): number {
    const duration =
        typeof half.duration === 'number'
            ? half.duration
            : tokens.duration[half.duration ?? 'base'];

    return (half.delay ?? 0) + duration;
}
