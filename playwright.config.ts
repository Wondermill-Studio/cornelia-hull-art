import { defineConfig, devices } from '@playwright/test';

/**
 * Browser tests. Run with `make e2e`, which resets the isolated
 * browser-testing instance and runs these in the Playwright container (see
 * docs/browser-testing.md). Never point them at the development site: tests
 * change data.
 *
 * Each run writes to its own folder under storage/app/browser/runs/, which
 * git ignores, so two runs never delete each other's traces. The id is set
 * here once, in the main process; the worker processes inherit it.
 */
process.env.E2E_RUN_ID ??= new Date().toISOString().replace(/[:.]/g, '-');
const output = `storage/app/browser/runs/${process.env.E2E_RUN_ID}`;

export const viewports = {
    desktop: {
        ...devices['Desktop Chrome'],
        viewport: { width: 1440, height: 900 },
    },
    tablet: {
        ...devices['Desktop Chrome'],
        viewport: { width: 820, height: 1180 },
    },
    mobile: { ...devices['Pixel 7'] },
};
export const viewportNames = ['desktop', 'tablet', 'mobile'] as const;

export default defineConfig({
    testDir: 'tests/Browser',
    // Not tests of behaviour: `make screenshots`, `make guide-screenshots`.
    testIgnore: ['**/screenshots.spec.ts', '**/guide-screenshots.spec.ts'],
    // Signs in once per role for the tests that start signed in (auth.ts).
    globalSetup: './tests/Browser/global-setup.ts',
    outputDir: `${output}/results`,
    fullyParallel: true,
    // Twice Playwright's default. With eight workers the longer tests take
    // 20 to 28 seconds on a quiet machine and a third more on a busy one;
    // in three whole runs on 10 December 2026 five of them ran past 30
    // with no assertion failing. What a page must do in time is asserted
    // where it matters (`expect` keeps its 5 seconds), not by this limit.
    timeout: 60_000,
    forbidOnly: Boolean(process.env.CI),
    retries: process.env.CI ? 1 : 0,
    reporter: [
        ['list'],
        ['html', { outputFolder: `${output}/report`, open: 'never' }],
    ],
    use: {
        // The browser-testing instance (APP_URL in .env.e2e).
        baseURL: process.env.PLAYWRIGHT_BASE_URL ?? 'http://localhost:8100',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        // 1. The public pages of a site with nothing on it, before any test
        //    puts a piece on the site (public-empty.spec.ts).
        {
            name: 'public-empty',
            testMatch: /public-empty\.spec\.ts$/,
            use: viewports.desktop,
        },
        // 2. Every other test, once the empty site has been seen.
        ...viewportNames.map((name) => ({
            name,
            use: viewports[name],
            testIgnore: [
                '**/screenshots.spec.ts',
                '**/guide-screenshots.spec.ts',
                /public-.*\.spec\.ts$/,
                /public\.setup\.ts$/,
                /[\\/]shop-[^\\/]*\.spec\.ts$/,
                /[\\/]shop\.(setup|teardown)\.ts$/,
            ],
            dependencies: ['public-empty'],
        })),
        // 3. The sample pieces of `demo:artwork`, then the public pages'
        //    tests (public-*.spec.ts), alongside the others.
        {
            name: 'public-samples',
            testMatch: /public\.setup\.ts$/,
            use: viewports.desktop,
            dependencies: ['public-empty'],
        },
        ...viewportNames.map((name) => ({
            name: `public-${name}`,
            use: viewports[name],
            testMatch: /public-(?!empty).*\.spec\.ts$/,
            dependencies: ['public-samples'],
        })),
        // 4. The shop. Turning it on changes every public page (the cart
        //    link, the prices), and every test above expects the site as
        //    it is with the shop off. So the shop is opened only once all
        //    of them are done, its tests (shop-*.spec.ts) run, and it is
        //    closed again.
        {
            name: 'shop-open',
            testMatch: /shop\.setup\.ts$/,
            use: viewports.desktop,
            dependencies: [
                ...viewportNames,
                ...viewportNames.map((name) => `public-${name}`),
            ],
            teardown: 'shop-closed',
        },
        {
            name: 'shop-closed',
            testMatch: /shop\.teardown\.ts$/,
            use: viewports.desktop,
        },
        ...viewportNames.map((name) => ({
            name: `shop-${name}`,
            use: viewports[name],
            testMatch: /[\\/]shop-[^\\/]*\.spec\.ts$/,
            dependencies: ['shop-open'],
        })),
    ],
});
