import { test } from '@playwright/test';
import { settle, themed, themes } from './support';

/**
 * Not a test of behaviour: writes a full-page screenshot of each styleguide
 * page in each theme and viewport for a person to review.
 * Run with `make screenshots`.
 */
const pages = [
    { name: 'styleguide', path: '/styleguide' },
    { name: 'home', path: '/styleguide/home' },
];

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
