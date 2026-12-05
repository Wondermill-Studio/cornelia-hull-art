import { defineConfig } from '@playwright/test';
import base from './playwright.config';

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
});
