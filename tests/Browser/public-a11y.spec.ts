import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { accessibilityFindings, firefoxCrashes } from './a11y-support';
import type { KnownFinding } from './a11y-support';
import { fields } from './contact-support';
import { whole } from './public-support';
import { settle, themed, themes } from './support';
import type { ThemeSlug } from './support';

/**
 * The automated accessibility check (axe-core, WCAG 2.1 A and AA) on every
 * kind of public page, with the sample pieces on the site
 * (public.setup.ts): in each theme on the laptop window, since the themes
 * change every colour, and in the first theme on the phone, where the
 * layout and the menu differ. The tablet adds nothing to either.
 *
 * It supplements the review by a person with keyboard and screen reader;
 * it does not replace it (a11y-support.ts).
 */

/**
 * Findings left as they are for the design refinement, each recorded in
 * docs/project-status.md. Empty when there are none.
 */
const known: Partial<Record<ThemeSlug, KnownFinding[]>> = {};

/** The page as a visitor has it once everything has arrived and stopped. */
async function ready(page: Page): Promise<void> {
    await settle(page);
    await whole(page);
}

async function check(page: Page, theme: ThemeSlug): Promise<void> {
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    expect(await accessibilityFindings(page, { known: known[theme] })).toEqual(
        [],
    );
}

for (const theme of themes) {
    test.describe(`accessibility in ${theme}`, () => {
        test.beforeEach(async ({ page, browserName }, testInfo) => {
            test.skip(browserName === 'firefox', firefoxCrashes);
            test.skip(
                testInfo.project.name === 'public-tablet',
                'the laptop and the phone cover both layouts',
            );
            test.skip(
                testInfo.project.name === 'public-mobile' &&
                    theme !== themes[0],
                'colours are checked on the laptop; one theme shows the phone layout',
            );
            // What is checked is the page at rest, not a moment of an
            // entrance: a part still fading in has no contrast to measure.
            await page.emulateMedia({ reducedMotion: 'reduce' });
        });

        test('home', async ({ page }) => {
            await page.goto(themed('/', theme));
            await ready(page);
            await check(page, theme);
        });

        test('the gallery, and the gallery with a collection and a subject chosen', async ({
            page,
        }) => {
            await page.goto(themed('/gallery', theme));
            await ready(page);
            await check(page, theme);

            await page.goto(
                themed('/gallery', theme) +
                    '&collection=stones&subject=wildlife',
            );
            await ready(page);
            const collection = page
                .getByRole('group', { name: 'Filter the gallery' })
                .getByRole('button', { name: 'Collection: Stones' });
            await expect(collection).toBeVisible();
            await check(page, theme);

            // And with a filter's menu open.
            await collection.click();
            await expect(page.getByRole('menu')).toBeVisible();
            await check(page, theme);
        });

        test('a piece, and its zoomed picture', async ({ page }) => {
            await page.goto(themed('/artwork/heron-at-first-light', theme));
            await ready(page);
            await check(page, theme);

            await page.getByRole('link', { name: /Zoom in/ }).click();
            await expect(page.getByRole('dialog')).toBeVisible();
            await check(page, theme);
        });

        test('a page of hers', async ({ page }) => {
            await page.goto(themed('/sample-workshops-page', theme));
            await ready(page);
            await check(page, theme);
        });

        test('Contact: the form, and the form refused', async ({ page }) => {
            await page.goto(themed('/contact', theme));
            await ready(page);
            await check(page, theme);

            // Sent empty: every field says what it needs.
            const form = fields(page);
            await form.send.click();
            await expect(form.name).toHaveAttribute('aria-invalid', 'true');
            await expect(form.message).toHaveAttribute('aria-invalid', 'true');
            await check(page, theme);
        });

        test('"not found"', async ({ page }) => {
            const response = await page.goto(
                themed('/nothing-is-at-this-address', theme),
            );
            expect(response?.status()).toBe(404);
            await settle(page);
            await check(page, theme);
        });
    });
}
