/*
 * The site's motion layer (docs/motion.md): tokens read from CSS, named
 * presets, and the transition between public pages.
 */
export {
    PageMotion,
    PageScenery,
    PageTransition,
    useArrivedEarlier,
    useIsLeavingPage,
    useOwnPage,
} from './page-transition';
export {
    defaultPreset,
    mergeHalf,
    motionDefaults,
    motionPresets,
    photoReveal,
    presetNames,
    resolveTransition,
    themeMotion,
} from './presets';
export type {
    Direction,
    HalfChoice,
    MotionHalf,
    MotionPreset,
    PageTransitionConfig,
    PhotoReveal,
    PresetName,
    SpringSettings,
} from './presets';
export { loadMotionFeatures, motionAnimate, useMotionReady } from './ready';
export { readMotionTokens, stillTokens, useMotionTokens } from './tokens';
export type { CubicBezier, MotionTokens } from './tokens';
export { buildVariants, perspectiveTemplate } from './variants';
export type { SceneRest } from './variants';
