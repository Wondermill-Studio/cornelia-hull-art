import { defineConfig, devices } from '@playwright/test';
import base from './playwright.config';

/**
 * The pictures in the guide (`make guide-screenshots`): only
 * tests/Browser/guide-screenshots.spec.ts, one test at a time in a fixed
 * order, written to docs/guide/images/. A laptop window 1280 wide, and a
 * phone 390 wide at twice the sharpness.
 */
export default defineConfig({
    ...base,
    testIgnore: undefined,
    testMatch: '**/guide-screenshots.spec.ts',
    fullyParallel: false,
    workers: 1,
    reporter: [['list']],
    projects: [
        {
            name: 'guide',
            use: {
                ...devices['Desktop Chrome'],
                viewport: { width: 1280, height: 800 },
                deviceScaleFactor: 1,
            },
        },
        {
            name: 'guide-phone',
            use: {
                ...devices['Pixel 7'],
                viewport: { width: 390, height: 780 },
                deviceScaleFactor: 2,
            },
        },
    ],
});
