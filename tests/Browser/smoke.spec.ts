import { expect, test } from '@playwright/test';
import { settle, themed, themes, watchForProblems } from './support';

// The small browser gate that CI runs on every push (`make e2e-gate`
// locally). Add a test to it only if it is fast and has never been flaky.
const gate = { tag: '@gate' };

test(
    'the test instance serves compiled assets, not the Vite dev server',
    gate,
    async ({ request }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'one check is enough');

        const response = await request.get('/styleguide');
        const html = await response.text();

        expect(response.ok()).toBe(true);
        expect(html).toMatch(/src="[^"]*\/build\/assets\/[^"]+\.js"/);
        expect(html).not.toContain('@vite/client');
        expect(html).not.toContain(':5173');
    },
);

// The public home page and gallery, whatever is on the site when this runs.
for (const path of ['/', '/gallery', '/styleguide', '/styleguide/home']) {
    for (const theme of themes) {
        test(`${path} loads cleanly in ${theme}`, gate, async ({ page }) => {
            const problems = watchForProblems(page);

            await page.goto(themed(path, theme));
            await settle(page);

            await expect(page.locator('html')).toHaveAttribute(
                'data-theme',
                theme,
            );
            expect(problems).toEqual([]);

            const overflow = await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            );
            expect(overflow, 'no horizontal overflow').toBeLessThanOrEqual(0);
        });
    }
}
