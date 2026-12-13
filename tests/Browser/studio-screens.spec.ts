import { expect } from '@playwright/test';
import { signedInAs, test } from './auth';

/**
 * What Home, Artwork and Pages show, from the browser-test fixtures
 * (database/seeders/BrowserTestingSeeder.php): three drafts (one without a
 * title), two pieces on the site and a hidden one; About and Contact as
 * drafts and one page on the site. Read-only, so safe in parallel; other
 * tests add pieces and pages of their own, so these look for the seeded
 * ones by name.
 */
test.use({ storageState: signedInAs('editor') });

test.beforeEach(({ page: _page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'one viewport is enough');
});

test('Home lists the drafts and offers only actions that lead somewhere', async ({
    page,
}) => {
    await page.goto('/studio');

    // Other tests add pieces of their own (artwork.spec.ts), so the counts
    // and the order are checked in HomeTest; here, that the seeded drafts
    // are counted and each row leads to its piece.
    await expect(page.getByText(/\d+ pieces are still drafts\./)).toBeVisible();
    const drafts = page
        .getByRole('list', { name: 'Drafts' })
        .getByRole('listitem');
    await expect(drafts.first()).toBeVisible();

    for (const link of await drafts.getByRole('link').all()) {
        await expect(link).toHaveAttribute(
            'href',
            /\/studio\/artwork\/\d+\/edit$/,
        );
    }

    await expect(
        page.getByRole('link', { name: /Edit my About page/ }),
    ).toBeVisible();

    await page.getByRole('link', { name: /Add a piece/ }).click();
    await expect(page).toHaveURL(/\/studio\/artwork\/add$/);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Add a piece' }),
    ).toBeVisible();

    await page.goto('/studio');
    await page.getByRole('link', { name: /Find a piece/ }).click();
    await expect(page).toHaveURL(/\/studio\/artwork$/);
});

test('Artwork lists every piece with its status in words', async ({ page }) => {
    // Other tests add pieces of their own; the seeded ones are all named
    // "Sample …", but for the one without a title.
    await page.goto('/studio/artwork?search=Sample');

    const pieces = page
        .getByRole('list', { name: 'Pieces' })
        .getByRole('listitem');
    await expect(pieces).toHaveCount(5);
    await expect(page.getByText('5 pieces')).toBeVisible();

    for (const [title, status] of [
        ['Sample harbour at dusk', 'On the site'],
        ['Sample old fox', 'Hidden'],
        ['Sample two herons', 'Draft'],
    ]) {
        await expect(pieces.filter({ hasText: title })).toContainText(status);
    }

    // The seeded piece without a title is a draft. Other tests leave
    // drafts of their own, newest first, so it may be a page or two on.
    await page.goto('/studio/artwork?state=draft');
    const untitled = page
        .getByRole('list', { name: 'Pieces' })
        .getByRole('listitem')
        .filter({ hasText: 'Untitled piece' });
    const next = page.getByRole('link', { name: 'Next page' });

    for (let turns = 0; turns < 10; turns += 1) {
        await expect(
            page.getByRole('list', { name: 'Pieces' }).getByRole('listitem'),
        ).not.toHaveCount(0);

        if ((await untitled.count()) > 0 || (await next.count()) === 0) {
            break;
        }

        const from = page.url();
        await next.click();
        await expect(page).not.toHaveURL(from);
    }

    await expect(untitled.first()).toContainText('Draft');

    // Each row leads to its piece.
    await page.goto('/studio/artwork?search=Sample');
    await pieces
        .filter({ hasText: 'Sample two herons' })
        .getByRole('link', { name: 'Sample two herons' })
        .click();
    await expect(page).toHaveURL(/\/studio\/artwork\/\d+\/edit$/);
    await expect(page.getByRole('textbox', { name: /^Title/ })).toHaveValue(
        'Sample two herons',
    );
});

test('Pages lists the site pages with their status, each leading to its editor', async ({
    page,
}) => {
    await page.goto('/studio/pages');

    // Other tests add pages of their own (autosave.spec.ts); the site's
    // pages come first.
    const pages = page
        .getByRole('list', { name: 'Pages' })
        .getByRole('listitem');
    await expect(pages.nth(0)).toContainText('About');
    await expect(pages.nth(0)).toContainText('Draft');
    await expect(pages.nth(1)).toContainText('Commissions');
    await expect(pages.nth(2)).toContainText('Contact');
    await expect(
        pages.filter({ hasText: 'Sample workshops page' }),
    ).toContainText('On the site');

    await pages.nth(0).getByRole('link', { name: 'About' }).click();
    await expect(page).toHaveURL(/\/studio\/pages\/\d+\/edit$/);
    await expect(page.getByLabel('Title')).toHaveValue('About');
});
