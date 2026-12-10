import { expect, test } from '@playwright/test';
import { settle, themes, watchForProblems } from './support';

/**
 * Public-facing theme picker in the footer and home-logo theme cycling (D-210).
 *
 * Visitors can pick any theme from the coloured dots at the right end of the
 * footer; their choice is remembered in the `site_theme` cookie across pages.
 * Clicking the Cornelia Hull wordmark goes to the home page from other pages,
 * and cycles through themes when already on the home page, at most once per
 * second.
 */

test.describe('public theme picker and home-logo cycling', () => {
    test.beforeEach(({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'behavioural check; layout and focus are verified on all viewports by site-home and public-a11y',
        );
    });

    test('footer dot picker sits to the right of the footer links, switches themes and persists across pages', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/');
        await settle(page);

        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'morning-mist',
        );

        const footer = page.getByRole('contentinfo');
        const nav = footer.getByRole('navigation', { name: 'Footer' });
        const picker = footer.getByRole('group', { name: 'Site theme' });
        await expect(picker).toBeVisible();

        const buttons = picker.getByRole('button');
        await expect(buttons).toHaveCount(themes.length);
        await expect(
            picker.getByRole('button', { name: 'Morning Mist & Spruce' }),
        ).toHaveAttribute('aria-pressed', 'true');

        // Positioned on the right end of the footer links row on desktop.
        const navBox = await nav.boundingBox();
        const pickerBox = await picker.boundingBox();
        expect(navBox).not.toBeNull();
        expect(pickerBox).not.toBeNull();
        expect(pickerBox!.x).toBeGreaterThan(navBox!.x + navBox!.width - 1);

        // Pick Blue Hour & Deep Pines from the footer pill.
        await Promise.all([
            page.waitForEvent('load'),
            picker
                .getByRole('button', { name: 'Blue Hour & Deep Pines' })
                .click(),
        ]);
        await settle(page);

        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );
        await expect(page.locator('html')).toHaveAttribute(
            'data-scheme',
            'dark',
        );
        await expect(
            picker.getByRole('button', { name: 'Blue Hour & Deep Pines' }),
        ).toHaveAttribute('aria-pressed', 'true');

        // Choice persists across navigation and reloads without ?theme=.
        await page
            .getByRole('banner')
            .getByRole('link', { name: 'Gallery' })
            .click();
        await expect(page).toHaveURL(/\/gallery$/);
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );

        await page.reload();
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );

        // Visit a content page (/contact) and switch theme from its quiet shoreline footer.
        await page.goto('/contact');
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );
        await expect(footer).toHaveAttribute('data-scenery', 'quiet');

        await Promise.all([
            page.waitForEvent('load'),
            picker
                .getByRole('button', { name: 'Rose Dawn Over the Peaks' })
                .click(),
        ]);
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'rose-dawn',
        );
        await expect(page).toHaveURL(/\/contact$/);

        expect(problems).toEqual([]);
    });

    test('clicking the Cornelia Hull logo goes home first, then cycles themes at most once per second', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        // Start on Gallery: first click on the logo navigates to Home without cycling.
        await page.goto('/gallery');
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'morning-mist',
        );

        const brand = () =>
            page
                .getByRole('banner')
                .getByRole('link', { name: 'Cornelia Hull' });

        await brand().click();
        await expect(page).toHaveURL(/\/$/);
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'morning-mist',
        );

        // Now on Home: rapid double-click cycles once (to birch-shore), never skipping.
        await Promise.all([
            page.waitForEvent('load'),
            (async () => {
                await brand().click();
                await brand()
                    .click({ force: true })
                    .catch(() => {});
            })(),
        ]);
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'birch-shore',
        );

        // Cooldown timestamp is persisted across the full page reload.
        const recorded = await page.evaluate(() =>
            Number(window.sessionStorage.getItem('site_theme_cycle_at') ?? '0'),
        );
        expect(recorded).toBeGreaterThan(0);

        // Clicking again within 1 second of the recorded cycle time is throttled.
        // Anchor the stored timestamp to 200ms ago so slow test loads never mask the check.
        await page.evaluate(() => {
            window.sessionStorage.setItem(
                'site_theme_cycle_at',
                String(Date.now() - 200),
            );
        });
        await brand().click();
        await page.waitForTimeout(250);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'birch-shore',
        );

        // Once the 1-second cooldown elapses, the next click advances to rose-dawn.
        await page.waitForTimeout(850);
        await Promise.all([page.waitForEvent('load'), brand().click()]);
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'rose-dawn',
        );

        // Wrap around from the last theme (blue-hour) back to morning-mist.
        await page.context().addCookies([
            {
                name: 'site_theme',
                value: 'blue-hour',
                url: page.url(),
            },
        ]);
        await page.reload();
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );

        await page.waitForTimeout(1050);
        await Promise.all([page.waitForEvent('load'), brand().click()]);
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'morning-mist',
        );

        expect(problems).toEqual([]);
    });
});
