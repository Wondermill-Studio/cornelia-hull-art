import { defineConfig, devices } from '@playwright/test';
import base from './playwright.config';

/**
 * A focused selection of the browser tests in Firefox or WebKit
 * (`make e2e-browsers`; docs/browser-testing.md). Not part of `make e2e` or
 * of CI's browser gate, which stay on Chromium.
 *
 * One engine per run, named in E2E_ENGINE: the projects keep the names of
 * the main configuration (`desktop`, `public-desktop`, …), because many
 * tests choose where they run by those names. `make e2e-browsers` runs this
 * once for each engine, each on a freshly reset instance.
 *
 * Playwright's WebKit is not Safari: it is the WebKit engine built for
 * Linux, without Apple's media, font and form-control layers. It finds
 * engine differences early; it does not replace a check in real Safari.
 */
const engines = {
    firefox: {
        desktop: devices['Desktop Firefox'],
        // Firefox has no phone emulation in Playwright (no `isMobile`).
        phone: null,
    },
    webkit: {
        desktop: devices['Desktop Safari'],
        phone: devices['iPhone 15'],
    },
} as const;

const name = process.env.E2E_ENGINE as keyof typeof engines | undefined;

if (name === undefined || !(name in engines)) {
    throw new Error(
        'Say which engine: E2E_ENGINE=firefox or E2E_ENGINE=webkit (make e2e-browsers does).',
    );
}

const engine = engines[name];
const desktop = {
    ...engine.desktop,
    viewport: { width: 1440, height: 900 },
};

/**
 * The studio journeys worth repeating in another engine: signing in, a
 * piece with photographs (upload, drag and drop, states), a page, and the
 * save states. The public pages' tests (public-*.spec.ts) all run.
 */
const studio = [
    'smoke',
    'studio-sign-in',
    'account-security',
    'artwork',
    'artwork-states',
    // Dragging a tile and selecting words in it are each browser's own.
    'collection-covers',
    'pages',
    'autosave',
    'a11y-studio',
    // Where the engines differ most in what they do themselves: the
    // keyboard focus after a dialog, and a page that could not be shown.
    'studio-focus',
    'problems',
    // The home page's line of phrases is laid out with container units.
    'site-home',
    // The first paint: the look by the device's setting, and the arrival.
    'site-theme-device',
    'site-arrival',
].map((name) => new RegExp(`(^|/)${name}\\.spec\\.ts$`));

export default defineConfig({
    ...base,
    // Slower engines in a container: more room, and fewer at once.
    timeout: 60_000,
    expect: { timeout: 10_000 },
    workers: 4,
    projects: [
        {
            name: 'public-empty',
            testMatch: /public-empty\.spec\.ts$/,
            use: desktop,
        },
        {
            name: 'desktop',
            use: desktop,
            testMatch: studio,
            dependencies: ['public-empty'],
        },
        {
            name: 'public-samples',
            testMatch: /public\.setup\.ts$/,
            use: desktop,
            dependencies: ['public-empty'],
        },
        {
            name: 'public-desktop',
            use: desktop,
            testMatch: /public-(?!empty).*\.spec\.ts$/,
            dependencies: ['public-samples'],
        },
        ...(engine.phone
            ? [
                  {
                      name: 'public-mobile',
                      use: engine.phone,
                      testMatch: /public-(?!empty).*\.spec\.ts$/,
                      dependencies: ['public-samples'],
                  },
              ]
            : []),
    ],
});
