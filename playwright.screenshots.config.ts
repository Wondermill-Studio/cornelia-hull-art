import { defineConfig } from '@playwright/test';
import base, { viewportNames, viewports } from './playwright.config';

/**
 * Screenshot run (`make screenshots`): only tests/Browser/screenshots.spec.ts,
 * one worker so the files are written in a stable order.
 */
export default defineConfig({
    ...base,
    testIgnore: undefined,
    testMatch: '**/screenshots.spec.ts',
    fullyParallel: false,
    workers: 2,
    reporter: [['list']],
    // The three viewports only: not the ordering of the test run's projects.
    projects: viewportNames.map((name) => ({ name, use: viewports[name] })),
});
