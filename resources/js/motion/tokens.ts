/*
 * The motion tokens, as the script layer sees them (docs/motion.md).
 *
 * They are defined once, as CSS custom properties beside the other theme
 * tokens (`--motion-*` in resources/css/app.css; a theme's stylesheet may
 * set any of them). CSS uses them through utilities such as `duration-base`
 * and `ease-enter`; this file reads the same properties from the page, so
 * an animation run from a script keeps time with one run from CSS.
 */

import { useSyncExternalStore } from 'react';

/** The four numbers of a cubic-bezier() easing. */
export type CubicBezier = readonly [number, number, number, number];

export const durationNames = ['fast', 'base', 'slow', 'slower'] as const;
export const easeNames = ['standard', 'enter', 'exit'] as const;
export const distanceNames = ['sm', 'md', 'lg', 'xl'] as const;
export const scaleNames = ['subtle', 'reveal'] as const;

export type DurationName = (typeof durationNames)[number];
export type EaseName = (typeof easeNames)[number];
export type DistanceName = (typeof distanceNames)[number];
export type ScaleName = (typeof scaleNames)[number];

export type MotionTokens = {
    /** Seconds. */
    duration: Record<DurationName, number>;
    /** Seconds between the parts of a page that arrive in turn. */
    stagger: number;
    ease: Record<EaseName, CubicBezier>;
    /** Pixels. */
    distance: Record<DistanceName, number>;
    scale: Record<ScaleName, number>;
    /** Degrees a pane turns through. */
    turn: number;
    /** Pixels between the viewer and a turning pane. */
    perspective: number;
    spring: { stiffness: number; damping: number };
};

const linear: CubicBezier = [0, 0, 1, 1];

/**
 * What is used where a token cannot be read (no stylesheet, or a value in
 * a form this file does not understand): nothing moves. Deliberately not a
 * second copy of the design's values; those live in CSS only.
 */
export const stillTokens: MotionTokens = {
    duration: { fast: 0, base: 0, slow: 0, slower: 0 },
    stagger: 0,
    ease: { standard: linear, enter: linear, exit: linear },
    distance: { sm: 0, md: 0, lg: 0, xl: 0 },
    scale: { subtle: 1, reveal: 1 },
    turn: 0,
    perspective: 1000,
    spring: { stiffness: 260, damping: 30 },
};

/** "150ms" or "0.15s", in seconds. */
function seconds(value: string): number | undefined {
    const match = /^(-?[\d.]+)(ms|s)$/.exec(value);

    if (!match) {
        return undefined;
    }

    const amount = Number(match[1]);

    return match[2] === 'ms' ? amount / 1000 : amount;
}

/** "16px", "14deg" or a bare number. */
function amount(value: string, unit: string): number | undefined {
    const match = new RegExp(`^(-?[\\d.]+)${unit}$`).exec(value);

    return match ? Number(match[1]) : undefined;
}

/** "cubic-bezier(0.2, 0.7, 0.2, 1)". */
function bezier(value: string): CubicBezier | undefined {
    const match = /^cubic-bezier\(([^)]+)\)$/.exec(value);
    const numbers = match?.[1].split(',').map((part) => Number(part.trim()));

    return numbers?.length === 4 && numbers.every(Number.isFinite)
        ? (numbers as unknown as CubicBezier)
        : undefined;
}

function record<Name extends string, Value>(
    names: readonly Name[],
    read: (name: Name) => Value,
): Record<Name, Value> {
    return Object.fromEntries(
        names.map((name) => [name, read(name)]),
    ) as Record<Name, Value>;
}

/**
 * Reads the motion tokens as they apply to an element: the document by
 * default, which carries the site's theme. Any token that is missing or
 * unreadable takes its value from `stillTokens`.
 */
export function readMotionTokens(element?: Element | null): MotionTokens {
    if (typeof window === 'undefined') {
        return stillTokens;
    }

    const style = window.getComputedStyle(element ?? document.documentElement);
    const token = (name: string) =>
        style.getPropertyValue(`--motion-${name}`).trim();
    const still = stillTokens;

    return {
        duration: record(
            durationNames,
            (name) =>
                seconds(token(`duration-${name}`)) ?? still.duration[name],
        ),
        stagger: seconds(token('stagger')) ?? still.stagger,
        ease: record(
            easeNames,
            (name) => bezier(token(`ease-${name}`)) ?? still.ease[name],
        ),
        distance: record(
            distanceNames,
            (name) =>
                amount(token(`distance-${name}`), 'px') ?? still.distance[name],
        ),
        scale: record(
            scaleNames,
            (name) => amount(token(`scale-${name}`), '') ?? still.scale[name],
        ),
        turn: amount(token('rotate-turn'), 'deg') ?? still.turn,
        perspective: amount(token('perspective'), 'px') ?? still.perspective,
        spring: {
            stiffness:
                amount(token('spring-stiffness'), '') ?? still.spring.stiffness,
            damping:
                amount(token('spring-damping'), '') ?? still.spring.damping,
        },
    };
}

let read: MotionTokens | undefined;

const never = () => () => {};

/**
 * The document's motion tokens, read once. (A change of theme is a full
 * page load, docs/theming.md.) On the server, and while the browser takes
 * over server-rendered HTML, it gives `stillTokens`, so both draw the same
 * page; a page at rest shows no token.
 */
export function useMotionTokens(): MotionTokens {
    return useSyncExternalStore(
        never,
        () => (read ??= readMotionTokens()),
        () => stillTokens,
    );
}
