import { expect, test } from '@playwright/test';
import { settle, themed, themes, watchForProblems } from './support';

for (const path of ['/styleguide', '/styleguide/home']) {
    for (const theme of themes) {
        test(`${path} loads cleanly in ${theme}`, async ({ page }) => {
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
