import type { Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { account, signedInAs, test } from './auth';
import { test as locked } from './settings-lock';
import { settle, watchForProblems } from './support';

/**
 * The Activity screen (work package 13): read-only, newest first, a page of
 * twenty-five at a time, narrowed by person and by kind of change. The lines
 * written by site settings and subjects are checked in site-settings.spec.ts,
 * which makes them. The fixture route below writes lines "by the system" so
 * there are more than a page of them.
 *
 * Behaviour is checked on the desktop project; the fit of the screen at every
 * width is in studio-fit.spec.ts.
 */
test.use({ storageState: signedInAs('administrator') });

test.beforeEach(({ page: _page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
});

function entries(page: Page): Locator {
    return page.getByRole('list', { name: 'Changes' }).getByRole('listitem');
}

// Holds the lock (settings-lock.ts), so that two copies of this test, which
// each write thirty lines, cannot push each other's lines off the first page.
locked.use({ storageState: signedInAs('administrator') });
locked.beforeEach(({ page: _page }, testInfo) => {
    locked.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
});

locked(
    "it lists the system's lines, newest first, and pages through them",
    async ({ page, request }, testInfo) => {
        const problems = watchForProblems(page);
        const summary = `Browser test ${testInfo.repeatEachIndex}-${Date.now().toString(36)}`;

        const added = await request.post('/e2e/fixtures/activity', {
            data: { count: 30, summary },
        });
        expect(added.status()).toBe(201);

        // Only the system's lines, so other tests' lines are not in the way.
        await page.goto('/studio/activity?person=system');
        await settle(page);

        await expect(
            page.getByRole('heading', { level: 1, name: 'Activity' }),
        ).toBeVisible();
        await expect(entries(page)).toHaveCount(25);
        await expect(page.getByText(/^1 to 25 of \d+ changes$/)).toBeVisible();
        await expect(page.getByText(/^Page 1 of \d+$/)).toBeVisible();

        // Newest first: of our lines, the last one written is above the one before.
        // (Another test may add lines of its own in between, so not "the first".)
        const newest = entries(page).filter({ hasText: `${summary} 30` });
        await expect(newest).toHaveCount(1);
        await expect(newest).toContainText('The system');
        await expect(newest).toContainText('Created');
        await expect(newest).toContainText(/Today at \d/);
        const texts = await entries(page).allTextContents();
        const at = (n: number) =>
            texts.findIndex((t) => t.includes(`${summary} ${n}`));
        expect(at(30)).toBeGreaterThanOrEqual(0);
        expect(at(30)).toBeLessThan(at(29));

        // Read-only: nothing here edits or deletes a line.
        await expect(
            page
                .getByRole('main')
                .getByRole('button', { name: /edit|delete|remove|clear/i }),
        ).toHaveCount(0);

        // Newest first, then on to the older ones, and back.
        await expect(
            page.getByRole('link', { name: 'Newer changes' }),
        ).toHaveCount(0);
        await page.getByRole('link', { name: 'Older changes' }).click();
        await expect(page).toHaveURL(/page=2/);
        await expect(page).toHaveURL(/person=system/);
        await expect(page.getByText(/^Page 2 of \d+$/)).toBeVisible();
        expect(await entries(page).count()).toBeGreaterThanOrEqual(5);
        await expect(
            entries(page).filter({ hasText: `${summary} 30` }),
        ).toHaveCount(0);
        await page.getByRole('link', { name: 'Newer changes' }).click();
        await expect(
            entries(page).filter({ hasText: `${summary} 30` }),
        ).toHaveCount(1);

        expect(problems).toEqual([]);
    },
);

test('it can be narrowed to a person and to a kind of change, and says so when nothing matches', async ({
    page,
    request,
}) => {
    await request.post('/e2e/fixtures/activity', {
        data: { count: 1, summary: 'For the filters' },
    });

    await page.goto('/studio/activity');
    await settle(page);

    const everyone = page.getByRole('combobox', { name: /Show changes by/ });
    const kind = page.getByRole('combobox', {
        name: /Show this kind of change/,
    });
    await expect(everyone).toContainText('Everyone');
    await expect(kind).toContainText('Every kind');

    await everyone.click();
    await page.getByRole('option', { name: 'The system' }).click();
    await expect(page).toHaveURL(/person=system/);
    await expect(entries(page).first()).toContainText('The system');
    for (const row of await entries(page).all()) {
        await expect(row).toContainText('The system');
    }

    await kind.click();
    await page
        .getByRole('option', { name: 'Reset someone’s second step' })
        .click();
    await expect(page).toHaveURL(/action=two_factor_reset/);
    await expect(
        page.getByRole('heading', { name: 'Nothing matches' }),
    ).toBeVisible();
    await expect(entries(page)).toHaveCount(0);

    await page.getByRole('button', { name: 'Show everything' }).click();
    await expect(page).not.toHaveURL(/person=|action=/);
    await expect(entries(page).first()).toBeVisible();
    await expect(everyone).toContainText('Everyone');
});

test('anything odd in the address is ignored rather than an error', async ({
    page,
    request,
}) => {
    // The filters are shown once the log holds something.
    await request.post('/e2e/fixtures/activity', {
        data: { count: 1, summary: 'For the odd address' },
    });
    const response = await page.goto(
        '/studio/activity?person=abc&action=nonsense&page=-3',
    );

    expect(response?.status()).toBe(200);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Activity' }),
    ).toBeVisible();
    await expect(
        page.getByRole('combobox', { name: /Show changes by/ }),
    ).toContainText('Everyone');
});

test('the person who did it is named, and the line leads to what they did it to', async ({
    page,
}) => {
    // A page made by a signed-in person is logged with their name.
    await page.goto('/studio/pages');
    await page.getByRole('button', { name: 'Add a page' }).click();
    await expect(page).toHaveURL(/\/studio\/pages\/(\d+)\/edit$/);
    const id = /\/pages\/(\d+)\/edit/.exec(page.url())?.[1];

    await page.goto('/studio/activity');
    const mine = entries(page).filter({
        has: page.locator(`a[href$="/studio/pages/${id}/edit"]`),
    });

    await expect(mine).toHaveCount(1);
    await expect(mine).toContainText('Created');
    await expect(mine).toContainText('Untitled page');
    await expect(mine).toContainText(account('administrator').name);

    await mine.getByRole('link').click();
    await expect(page).toHaveURL(new RegExp(`/studio/pages/${id}/edit$`));
});
