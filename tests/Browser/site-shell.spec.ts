import { expect, test as visitor } from '@playwright/test';
import { signedInAs, test as signedIn } from './auth';
import { settle, watchForProblems } from './support';

// What the application's shell gives every page, and what only the studio
// and the sign-in pages are given (the design audit's AU-34): the short
// messages' host, a landmark called "Notifications", and the remembered
// choice of a light or dark studio.

const notifications = 'section[aria-label^="Notifications"]';

for (const path of ['/', '/gallery', '/styleguide/home']) {
    visitor(
        `${path}: a visitor to the public site gets no notifications landmark and nothing to keep`,
        async ({ page, context }) => {
            const problems = watchForProblems(page);

            await page.goto(path);
            await settle(page);

            await expect(page.locator('html')).toHaveAttribute(
                'data-theme',
                /.+/,
            );
            await expect(page.locator(notifications)).toHaveCount(0);

            // Neither the cookie nor the stored value the studio's light or
            // dark choice uses; the public site never reads them.
            const cookies = await context.cookies();
            expect(cookies.map((cookie) => cookie.name)).not.toContain(
                'appearance',
            );
            expect(
                await page.evaluate(() => localStorage.getItem('appearance')),
            ).toBeNull();
            expect(problems).toEqual([]);
        },
    );
}

visitor(
    'the sign-in page has the messages’ host once, out of the way, and remembers light or dark',
    async ({ page, context }) => {
        await page.goto('/login');
        await settle(page);

        await expect(page.locator(notifications)).toHaveCount(1);

        // The host takes no place among the centred parts of the page.
        const box = await page.locator(notifications).boundingBox();
        expect(box === null || box.height === 0).toBe(true);

        const cookies = await context.cookies();
        expect(
            cookies.find((cookie) => cookie.name === 'appearance')?.value,
        ).toBe('system');
    },
);

signedIn.describe('in the studio', () => {
    signedIn.use({ storageState: signedInAs('administrator') });

    signedIn('the messages’ host is there, once', async ({ page }) => {
        await page.goto('/studio');
        await settle(page);

        await expect(page.locator(notifications)).toHaveCount(1);

        // Still once on a page of "My account", which sits inside the
        // studio's frame.
        await page.goto('/studio/account/appearance');
        await settle(page);

        await expect(page.locator(notifications)).toHaveCount(1);
    });
});
