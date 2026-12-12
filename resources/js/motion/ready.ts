import type { animate, FeatureBundle } from 'motion/react';
import { useSyncExternalStore } from 'react';

/*
 * Motion's animation code is not needed to show a page, so no page waits
 * for it (docs/motion.md, "Without the animation code"). It is asked for
 * once, after the first page is on the screen (`LazyMotion` calls
 * `loadMotionFeatures`). Until it has arrived, and for good if it never
 * does, the layer builds "as laid out, at once" for everything, exactly
 * as it does for reduced motion: every page is whole and in use; only the
 * movement is missing.
 */

let ready = false;
let animator: typeof animate | null = null;
let asked: Promise<FeatureBundle> | null = null;
const listeners = new Set<() => void>();

/** For `<LazyMotion features>`: the animation code, loaded once. */
export function loadMotionFeatures(): Promise<FeatureBundle> {
    asked ??= import('./features').then(
        (features) => {
            ready = true;
            animator = features.animate;
            listeners.forEach((listener) => listener());

            return features.default;
        },
        // It could not be loaded: stay as we are. (A promise that never
        // settles, because Motion has no "failed" state to be put in.)
        () => new Promise<FeatureBundle>(() => {}),
    );

    return asked;
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** Whether the animation code has arrived. Never on the server. */
export function useMotionReady(): boolean {
    return useSyncExternalStore(
        subscribe,
        () => ready,
        () => false,
    );
}

/**
 * Motion's `animate`, for a value a script animates itself (a gesture
 * settling: `photoReveal`). Nothing until the animation code has arrived:
 * the caller then goes to the end at once, as under reduced motion.
 */
export function motionAnimate(): typeof animate | null {
    return animator;
}
