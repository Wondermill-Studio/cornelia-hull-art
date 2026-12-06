import { expect, test } from '@playwright/test';
import {
    findCroppedArtwork,
    loadEverything,
    settle,
    themed,
    themes,
    watchForProblems,
} from './support';

/**
 * The public home page with the sample pieces on the site
 * (public.setup.ts), in each theme and on each viewport. Other tests put
 * pieces and pages of their own on the site meanwhile, so the checks are
 * about structure and the samples, not exact contents.
 */

for (const theme of themes) {
    test(`the home page in ${theme} shows the catalog whole and cleanly`, async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto(themed('/', theme));
        await settle(page);

        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page).toHaveTitle('Cornelia Hull');

        // One h1, the landmarks, and a heading for each section.
        await expect(page.locator('h1')).toHaveCount(1);
        await expect(page.getByRole('banner')).toHaveCount(1);
        await expect(page.getByRole('main')).toHaveCount(1);
        await expect(page.getByRole('contentinfo')).toHaveCount(1);
        await expect(
            page.getByRole('navigation', { name: 'Footer' }),
        ).toBeVisible();

        for (const name of ['Find your way in', 'Turn it over']) {
            await expect(
                page.getByRole('heading', { level: 2, name }),
            ).toBeVisible();
        }

        // The featured section leads to a piece; the collections to the
        // gallery, filtered.
        const featured = page.locator(
            'section[aria-labelledby="featured-title"]',
        );
        await expect(featured).toBeVisible();
        await expect(
            featured.locator('a[href^="/artwork/"]').first(),
        ).toBeVisible();

        const collections = page.locator(
            'section[aria-labelledby="collections-title"]',
        );
        for (const name of [
            'Stones',
            'Painted objects',
            'Paintings and drawings',
        ]) {
            await expect(
                collections.getByRole('link', { name: new RegExp(name) }),
            ).toHaveAttribute('href', /^\/gallery\?collection=/);
        }
        await expect(collections).toContainText(/\d+ pieces/i);

        // Never a way into the studio from the public site.
        await expect(page.locator('a[href*="/studio"]')).toHaveCount(0);
        await expect(page.locator('a[href*="/login"]')).toHaveCount(0);

        await loadEverything(page);
        const artwork = await findCroppedArtwork(page, 'main img');
        expect(artwork.count).toBeGreaterThan(3);
        expect(artwork.found).toEqual([]);

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow, 'no horizontal overflow').toBeLessThanOrEqual(0);
        expect(problems).toEqual([]);
    });
}

test('"Enter the gallery" leads to the gallery', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('link', { name: /Enter the gallery/i }).click();

    await expect(page).toHaveURL(/\/gallery$/);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Gallery' }),
    ).toBeVisible();
    await expect(page).toHaveTitle('Gallery · Cornelia Hull');
});
