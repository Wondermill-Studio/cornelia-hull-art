import { signedInAs, test } from './auth';
import { loadSamples } from './public-samples';
import { loadEverything, settle, themed, themes } from './support';

/**
 * Not a test of behaviour: writes a full-page screenshot of each styleguide
 * page in each theme and viewport, and of each studio screen in light and
 * dark, for a person to review. Run with `make screenshots`.
 */
const pages = [
    { name: 'styleguide', path: '/styleguide' },
    { name: 'home', path: '/styleguide/home' },
];

/**
 * The public pages with the sample pieces of `demo:artwork`, named
 * `public-{page}--{theme}--{viewport}.png`.
 */
const publicPages = [
    { name: 'home', path: '/' },
    { name: 'gallery', path: '/gallery' },
    { name: 'artwork', path: '/artwork/heron-at-first-light' },
    { name: 'not-found', path: '/artwork/not-here' },
];

test.describe('public', () => {
    test.beforeAll(async ({ request }) => {
        test.setTimeout(360_000);
        await loadSamples(request);
    });

    for (const { name, path } of publicPages) {
        for (const theme of themes) {
            test(`public ${name} ${theme}`, async ({ page }, testInfo) => {
                await page.goto(themed(path, theme));
                await settle(page);
                await loadEverything(page);
                await page.screenshot({
                    path: `storage/app/browser/screenshots/public-${name}--${theme}--${testInfo.project.name}.png`,
                    fullPage: true,
                });
            });
        }
    }
});

for (const { name, path } of pages) {
    for (const theme of themes) {
        test(`${name} ${theme}`, async ({ page }, testInfo) => {
            await page.goto(themed(path, theme));
            await settle(page);
            await page.screenshot({
                path: `storage/app/browser/screenshots/${name}--${theme}--${testInfo.project.name}.png`,
                fullPage: true,
            });
        });
    }
}

/**
 * Studio screens as an administrator (Cornelia's role), named
 * `studio-{screen}--{light|dark}--{viewport}.png`: what fits in the window
 * first, as she sees it on arrival. `…--full.png` is the whole page; there
 * the bars that stay in view (top bar, ActionBar) are drawn where they sat
 * in the window, not where she would see them while scrolling. On the
 * desktop project each is also taken at 1366 × 768, a common laptop, as
 * `laptop`.
 */
const studioScreens = [
    { name: 'home', path: '/studio' },
    { name: 'artwork', path: '/studio/artwork' },
    { name: 'pages', path: '/studio/pages' },
    { name: 'account', path: '/studio/account/profile' },
    { name: 'account-appearance', path: '/studio/account/appearance' },
    { name: 'reference', path: '/studio/reference' },
];

test.describe('studio', () => {
    test.use({ storageState: signedInAs('administrator') });

    for (const { name, path } of studioScreens) {
        for (const scheme of ['light', 'dark'] as const) {
            test(`studio ${name} ${scheme}`, async ({ page }, testInfo) => {
                const sizes: {
                    label: string;
                    width?: number;
                    height?: number;
                }[] = [{ label: testInfo.project.name }];

                if (testInfo.project.name === 'desktop') {
                    sizes.push({ label: 'laptop', width: 1366, height: 768 });
                }

                await page.emulateMedia({ colorScheme: scheme });

                for (const size of sizes) {
                    if (size.width && size.height) {
                        await page.setViewportSize({
                            width: size.width,
                            height: size.height,
                        });
                    }

                    await page.goto(path);
                    await settle(page);

                    const file = `storage/app/browser/screenshots/studio-${name}--${scheme}--${size.label}`;
                    await page.screenshot({ path: `${file}.png` });
                    await page.screenshot({
                        path: `${file}--full.png`,
                        fullPage: true,
                    });
                }
            });
        }
    }

    test('studio phone menu', async ({ page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'mobile',
            'the menu button is phone-only',
        );

        for (const scheme of ['light', 'dark'] as const) {
            // No slide-in, so the sheet is captured in place.
            await page.emulateMedia({
                colorScheme: scheme,
                reducedMotion: 'reduce',
            });
            await page.goto('/studio');
            await settle(page);
            await page.getByRole('button', { name: 'Menu' }).click();
            await page.getByRole('dialog').waitFor();
            await page.screenshot({
                path: `storage/app/browser/screenshots/studio-menu--${scheme}--mobile.png`,
            });
        }
    });
});
