import { expect } from '@playwright/test';
import {
    answerTwoFactorChallenge,
    createPerson,
    submitSignInFor,
    test,
} from './auth';
import { watchForProblems } from './support';

// Signing in and out through the real form. Viewport makes no difference to
// these, so they run on the desktop project only. Each signs in as a person
// of its own (auth.ts), so they can run in parallel and be repeated without
// meeting the sign-in limits or each other's codes. The fixture accounts sign
// in through the same form once per run, in global-setup.ts.
test.beforeEach(({ page: _page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'one viewport is enough');
});

test(
    'signing in as the owner lands on studio Home',
    { tag: '@gate' },
    async ({ page, request }) => {
        const problems = watchForProblems(page);
        const owner = await createPerson(request, {
            role: 'owner',
            name: 'Octavia Owner',
        });

        await submitSignInFor(page, owner);
        await answerTwoFactorChallenge(page, owner.totpSecret ?? '');
        await page.waitForURL(/\/studio$/);

        await expect(
            page.getByRole('heading', { level: 1, name: 'Hello, Octavia' }),
        ).toBeVisible();

        const person = page.locator('[data-test="signed-in-person"]');
        await expect(person).toContainText(owner.name);
        await expect(person).toContainText('Owner');
        expect(problems).toEqual([]);
    },
);

test('a disabled person cannot sign in', async ({ page, request }) => {
    const disabled = await createPerson(request, { disabled: true });

    await submitSignInFor(page, disabled);

    await expect(
        page.getByText(
            'The email address or password is not right. Please check them and try again.',
        ),
    ).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);

    await page.goto('/studio');
    await expect(page).toHaveURL(/\/login$/);
});

test('Sign out leaves the studio', async ({ page, request }) => {
    const person = await createPerson(request, { role: 'administrator' });

    await submitSignInFor(page, person);
    await answerTwoFactorChallenge(page, person.totpSecret ?? '');
    await page.waitForURL(/\/studio$/);

    await page
        .getByRole('navigation', { name: 'Studio' })
        .getByRole('button', { name: 'Sign out' })
        .click();
    await expect(page).not.toHaveURL(/\/studio/);

    await page.goto('/studio');
    await expect(page).toHaveURL(/\/login$/);
});
