import { defineConfig, devices } from '@playwright/test';

/**
 * Browser tests. Run with `make e2e`, which starts the Playwright container
 * beside the dev stack (see docs/browser-testing.md). Everything generated
 * goes under storage/app/browser/, which git ignores.
 */
const output = 'storage/app/browser';

export default defineConfig({
    testDir: 'tests/Browser',
    testIgnore: '**/screenshots.spec.ts',
    outputDir: `${output}/results`,
    fullyParallel: true,
    forbidOnly: Boolean(process.env.CI),
    retries: process.env.CI ? 1 : 0,
    reporter: [
        ['list'],
        ['html', { outputFolder: `${output}/report`, open: 'never' }],
    ],
    use: {
        baseURL:
            process.env.PLAYWRIGHT_BASE_URL ??
            'http://corneliahull.localhost:8000',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'desktop',
            use: {
                ...devices['Desktop Chrome'],
                viewport: { width: 1440, height: 900 },
            },
        },
        {
            name: 'tablet',
            use: {
                ...devices['Desktop Chrome'],
                viewport: { width: 820, height: 1180 },
            },
        },
        {
            name: 'mobile',
            use: { ...devices['Pixel 7'] },
        },
    ],
});
