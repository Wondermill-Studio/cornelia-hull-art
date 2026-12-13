/*
 * The part of Motion that animates. A module of its own so that it is
 * loaded after the page is on the screen, never before it (see
 * `loadMotionFeatures` in ./ready.ts and docs/motion.md).
 */
export { domAnimation as default } from 'motion/react';
/* For a value animated from a script (`motionAnimate` in ./ready.ts). */
export { animate } from 'motion/react';
