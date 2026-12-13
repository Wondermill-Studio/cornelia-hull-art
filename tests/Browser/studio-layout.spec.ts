import { expect } from '@playwright/test';
import { signedInAs, test } from './auth';
import { settle, watchForProblems } from './support';

/**
 * Every main studio screen fits the window without sideways scrolling and
 * loads without console errors, at laptop, tablet and phone widths, in light
 * and dark. On the desktop project (1440 × 900) each screen is also checked
 * at 1366 × 768, a common laptop.
 */
const screens = [
    { path: '/studio', heading: /^Hello, / },
    { path: '/studio/artwork', heading: 'Artwork' },
    { path: '/studio/made-to-order', heading: 'Made to order' },
    { path: '/studio/pages', heading: 'Pages' },
    { path: '/studio/pages/trash', heading: 'Trash' },
    { path: '/studio/account/profile', heading: 'My account' },
    { path: '/studio/reference', heading: 'Studio parts' },
];

test.use({ storageState: signedInAs('administrator') });

for (const scheme of ['light', 'dark'] as const) {
    test(`studio screens fit and load cleanly in ${scheme}`, async ({
        page,
    }, testInfo) => {
        const sizes: ({ width: number; height: number } | null)[] = [null];

        if (testInfo.project.name === 'desktop') {
            sizes.push({ width: 1366, height: 768 });
        }

        await page.emulateMedia({ colorScheme: scheme });
        // Collected over the whole test; checked after each screen.
        const problems = watchForProblems(page);

        for (const size of sizes) {
            if (size) {
                await page.setViewportSize(size);
            }

            for (const { path, heading } of screens) {
                const label = `${path} at ${page.viewportSize()?.width}px`;

                await page.goto(path);
                await settle(page);

                await expect(
                    page.getByRole('heading', { level: 1, name: heading }),
                    label,
                ).toBeVisible();
                await expect(page.locator('html')).toHaveClass(
                    scheme === 'dark' ? /\bdark\b/ : /^(?!.*\bdark\b)/,
                );

                const overflow = await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth -
                        document.documentElement.clientWidth,
                );
                expect(
                    overflow,
                    `${label}: no horizontal overflow`,
                ).toBeLessThanOrEqual(0);
                expect(problems, label).toEqual([]);
            }
        }
    });
}
