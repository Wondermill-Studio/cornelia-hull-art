import { expect, test } from '@playwright/test';
import { account, signInAs, submitSignIn } from './auth';
import { watchForProblems } from './support';

// Signing in and out through the real form. Viewport makes no difference to
// these, so they run on the desktop project only. Each signs in afresh, so
// keep them few: the form allows five attempts a minute per address.
test.beforeEach(({ page: _page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'one viewport is enough');
});

test(
    'signing in as the owner lands on studio Home',
    { tag: '@gate' },
    async ({ page }) => {
        const problems = watchForProblems(page);
        const owner = account('owner');

        await signInAs(page, 'owner');

        await expect(page).toHaveURL(/\/studio$/);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Hello, Olive' }),
        ).toBeVisible();

        const person = page.locator('[data-test="signed-in-person"]');
        await expect(person).toContainText(owner.name);
        await expect(person).toContainText(owner.roleLabel);
        expect(problems).toEqual([]);
    },
);

test('a disabled person cannot sign in', async ({ page }) => {
    await submitSignIn(page, 'disabled');

    await expect(
        page.getByText('These credentials do not match our records.'),
    ).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);

    await page.goto('/studio');
    await expect(page).toHaveURL(/\/login$/);
});

test('Sign out leaves the studio', async ({ page }) => {
    await signInAs(page, 'administrator');

    await page
        .getByRole('navigation', { name: 'Studio' })
        .getByRole('button', { name: 'Sign out' })
        .click();
    await expect(page).not.toHaveURL(/\/studio/);

    await page.goto('/studio');
    await expect(page).toHaveURL(/\/login$/);
});
