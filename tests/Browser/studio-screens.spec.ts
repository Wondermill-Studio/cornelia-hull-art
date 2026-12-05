import { expect, test } from '@playwright/test';
import { signedInAs } from './auth';

/**
 * What Home, Artwork and Pages show, from the browser-test fixtures
 * (database/seeders/BrowserTestingSeeder.php): three drafts (one without a
 * title), two pieces on the site and a hidden one; About and Contact as
 * drafts and one page on the site. Read-only, so safe in parallel.
 */
test.use({ storageState: signedInAs('editor') });

test.beforeEach(({ page: _page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'one viewport is enough');
});

test('Home lists the drafts and offers only actions that lead somewhere', async ({
    page,
}) => {
    await page.goto('/studio');

    await expect(page.getByText('3 pieces are still drafts.')).toBeVisible();
    const drafts = page
        .getByRole('list', { name: 'Drafts' })
        .getByRole('listitem');
    await expect(drafts).toHaveCount(3);
    await expect(drafts.nth(0)).toContainText('Sample blue stone');
    await expect(drafts.nth(0)).toContainText('Changed 20 minutes ago');
    await expect(drafts.nth(1)).toContainText('Untitled piece');
    await expect(drafts.nth(2)).toContainText('Sample two herons');

    // Add a piece and Edit my About page arrive with their screens
    // (work packages 7 and 9); until then they are not shown at all.
    await expect(page.getByRole('link', { name: /Add a piece/ })).toHaveCount(
        0,
    );
    await expect(
        page.getByRole('link', { name: /Edit my About page/ }),
    ).toHaveCount(0);

    await page.getByRole('link', { name: /Find a piece/ }).click();
    await expect(page).toHaveURL(/\/studio\/artwork$/);
});

test('Artwork lists every piece with its status in words', async ({ page }) => {
    await page.goto('/studio/artwork');

    const pieces = page
        .getByRole('list', { name: 'Pieces' })
        .getByRole('listitem');
    await expect(pieces).toHaveCount(6);
    await expect(page.getByText('6 pieces')).toBeVisible();

    for (const [title, status] of [
        ['Sample harbour at dusk', 'On the site'],
        ['Sample old fox', 'Hidden'],
        ['Sample two herons', 'Draft'],
        ['Untitled piece', 'Draft'],
    ]) {
        await expect(pieces.filter({ hasText: title })).toContainText(status);
    }

    // No dead ends: nothing to add or edit until those screens exist.
    await expect(page.getByRole('main').getByRole('link')).toHaveCount(0);
    await expect(page.getByRole('main').getByRole('button')).toHaveCount(0);
});

test('Pages lists the site pages with their status', async ({ page }) => {
    await page.goto('/studio/pages');

    const pages = page
        .getByRole('list', { name: 'Pages' })
        .getByRole('listitem');
    await expect(pages).toHaveCount(3);
    await expect(pages.nth(0)).toContainText('About');
    await expect(pages.nth(0)).toContainText('Draft');
    await expect(pages.nth(1)).toContainText('Contact');
    await expect(
        pages.filter({ hasText: 'Sample workshops page' }),
    ).toContainText('On the site');
});
