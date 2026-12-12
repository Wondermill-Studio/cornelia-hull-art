import { mkdirSync } from 'node:fs';
import type { Browser, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import type { Person } from './auth';
import {
    answerTwoFactorChallenge,
    createPerson,
    expectPath,
    openSecretLink,
    password,
    submitSignInFor,
    test,
} from './auth';
import { latestEmailTo, linkIn } from './mailpit';
import { settle, watchForProblems } from './support';
import { totp } from './totp';

/**
 * People (work package 11): inviting someone, who joins through the emailed
 * link; what an administrator is not offered; disabling and turning back on;
 * the owner's reset of someone's two-factor sign-in, after which the emailed
 * set-up link lets her set it up again.
 *
 * People needs a password confirmed in the last 15 minutes, so each test
 * signs in afresh as a person of its own (createPerson), never with the
 * shared sessions, and acts only on people it made. The list shows everyone
 * the run has made; rows are found by the person, never by position.
 *
 * No trace, screenshot or video is kept on failure: these tests open emailed
 * links and set-up keys. The fit check photographs only the People screen,
 * which shows neither.
 */
test.use({ trace: 'off', screenshot: 'off', video: 'off' });

const SHOTS = 'storage/app/browser/screenshots';

function unique(prefix: string): string {
    return `${prefix}-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`;
}

/** Signs in as a new person with this role and opens People. */
async function openPeopleAs(page: Page, person: Person): Promise<void> {
    await submitSignInFor(page, person);
    await answerTwoFactorChallenge(page, person.totpSecret ?? '');
    await expect(page).toHaveURL(/\/studio$/);
    // Home's fonts in first: leaving while they load would abort them.
    await settle(page);
    await page.goto('/studio/people');
    await expect(
        page.getByRole('heading', { level: 1, name: 'People' }),
    ).toBeVisible();
}

function rowOf(page: Page, person: { id: number }) {
    return page.locator(`[data-test="person-${person.id}"]`);
}

function invitationTo(page: Page, email: string) {
    return page
        .getByRole('list', { name: 'Invitations' })
        .getByRole('listitem')
        .filter({ hasText: email });
}

function stateOf(page: Page, person: { id: number }) {
    return page
        .locator('li', { has: rowOf(page, person) })
        .locator('[data-slot="person-state"]');
}

/** Sets up an authenticator app on the set-up screen; returns at Home. */
async function setUpAuthenticator(page: Page): Promise<void> {
    await expect(page).toHaveURL(/\/studio\/secure-your-account$/);
    await page
        .getByRole('button', { name: /Use an authenticator app/ })
        .click();
    await expect(
        page.getByRole('img', { name: /square code/ }).locator('svg'),
    ).toBeVisible();
    const setupKey = page.locator('[data-test="setup-key"]');
    await expect(setupKey).toHaveText(/^\s*[A-Z2-7]{16,}\s*$/);
    const key = ((await setupKey.textContent()) ?? '').trim();
    await page.getByRole('button', { name: 'Next' }).click();
    await page.locator('input[name="code"]').fill(totp(key));
    await page.getByRole('button', { name: 'Check the code' }).click();
    await page
        .getByLabel('I have kept my recovery codes somewhere safe')
        .check();
    await page.getByRole('button', { name: 'Finish' }).click();
    await expect(page).toHaveURL(/\/studio$/);
}

async function menuOf(page: Page): Promise<string[]> {
    const items = page
        .getByRole('navigation', { name: 'Studio' })
        .locator('a, button');

    return (await items.allInnerTexts()).map((text) =>
        text.replace(/\s+/g, ' ').trim(),
    );
}

async function freshPage(browser: Browser): Promise<Page> {
    const context = await browser.newContext();

    return context.newPage();
}

test.describe('journeys', () => {
    // Several sign-ins each, and an email to wait for.
    test.describe.configure({ timeout: 120_000 });

    test.beforeEach(({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'desktop',
            'one viewport is enough',
        );
    });

    test(
        'an owner invites an editor, who chooses a password, sets up the app and sees an editor’s studio',
        { tag: '@gate' },
        async ({ page, browser, request }) => {
            const problems = watchForProblems(page);
            const owner = await createPerson(request, {
                role: 'owner',
                name: 'Inviting Owner',
            });
            const name = 'Ada Invited';
            const email = `${unique('invitee')}@studio.e2e.test`;

            await openPeopleAs(page, owner);
            const sent = Date.now() - 2_000;
            await page.getByRole('button', { name: 'Invite someone' }).click();
            await expect(page.getByLabel('Their name')).toBeFocused();
            await page.getByLabel('Their name').fill(name);
            await page.getByLabel('Their email address').fill(email);
            await page.getByRole('radio', { name: /^Editor/ }).check();
            await page
                .getByRole('button', { name: 'Send the invitation' })
                .click();

            await expect(invitationTo(page, email)).toBeVisible();
            await expect(
                invitationTo(page, email).locator('[data-slot="person-state"]'),
            ).toHaveText('Invited, not yet joined');
            await expect(page.getByLabel('Their name')).toHaveValue('');

            // Her own browser, opening the link from her email.
            const text = await latestEmailTo(email, /invited/, {
                after: sent,
            });
            // Checked as true or false: a failure printing the email would
            // print its link.
            expect(text.includes('Inviting Owner')).toBe(true);
            expect(/editor/i.test(text)).toBe(true);
            const link = linkIn(text, '/invitation/');
            // The link starts with the site's own address (APP_URL, pinned
            // by App\Support\SiteAddress), whatever host the request used.
            // Checked as true or false, so a failure never prints the token.
            const site = String(test.info().project.use.baseURL);
            expect(text.includes(`${site}/invitation/`)).toBe(true);

            const hers = await freshPage(browser);
            // People is refused to her on purpose, below.
            const herProblems = watchForProblems(hers, {
                expected: [{ status: 403, path: '/studio/people' }],
            });
            await openSecretLink(hers, link);
            // The token leaves the address bar at once.
            await expectPath(hers, '/invitation');
            await expect(
                hers.getByRole('heading', { name: 'Choose your password' }),
            ).toBeVisible();
            const details = hers.locator('[data-test="invitation-details"]');
            await expect(details).toContainText(name);
            await expect(details).toContainText(email);
            await expect(details).toContainText('Editor');
            await expect(
                hers.getByRole('textbox', { name: /email/i }),
            ).toHaveCount(0);

            // The fixture accounts' test-only password, so that no new
            // password is written into the report.
            await hers.getByLabel('Choose a password').fill(password);
            await hers
                .getByLabel('Type the same password again')
                .fill(password);
            await hers
                .getByRole('button', { name: 'Save my password and continue' })
                .click();

            await setUpAuthenticator(hers);
            expect(await menuOf(hers)).toEqual([
                'Home',
                'Artwork',
                'Made to order',
                'Pages',
                'My account',
                'View the site',
                'Sign out',
            ]);
            const refused = await hers.goto('/studio/people');
            expect(refused?.status()).toBe(403);

            // The same link again: used up.
            const again = await freshPage(browser);
            await openSecretLink(again, link);
            await expectPath(again, '/invitation');
            await expect(
                again.getByRole('heading', {
                    name: 'This link no longer works',
                }),
            ).toBeVisible();

            // In People she is now an active editor, no longer invited.
            await page.reload();
            await expect(invitationTo(page, email)).toHaveCount(0);
            const row = page
                .getByRole('list', { name: 'People' })
                .getByRole('listitem')
                .filter({ hasText: email });
            await expect(row.locator('[data-slot="person-state"]')).toHaveText(
                'Active',
            );
            await expect(row).toContainText('Editor');
            await expect(row).toContainText(
                'Second step for signing in is set up',
            );

            expect(problems).toEqual([]);
            expect(herProblems).toEqual([]);
            await hers.context().close();
            await again.context().close();
        },
    );

    test(
        'an administrator is offered nothing for owners and administrators, and no role to give',
        { tag: '@gate' },
        async ({ page, request }) => {
            const problems = watchForProblems(page);
            const owner = await createPerson(request, {
                role: 'owner',
                name: 'An Owner Elsewhere',
            });
            const otherAdmin = await createPerson(request, {
                role: 'administrator',
                name: 'Another Administrator',
                twoFactor: false,
            });
            const editor = await createPerson(request, {
                role: 'editor',
                name: 'An Editor To Look After',
            });
            const admin = await createPerson(request, {
                role: 'administrator',
            });

            await openPeopleAs(page, admin);

            // Inviting: editors only.
            const invite = page.getByRole('group', {
                name: 'What may they do?',
            });
            await expect(invite.getByRole('radio')).toHaveCount(1);
            await expect(
                invite.getByRole('radio', { name: /^Editor/ }),
            ).toBeChecked();
            await expect(
                page.locator('[data-test="owner-only-note"]'),
            ).toHaveText(
                'You can invite editors, and turn an editor’s account off or back on. Only an owner can look after owners and administrators, change anyone’s role, reset someone’s second step for signing in, or send a set-up link.',
            );

            // An owner: nothing to press, and why.
            const ownerRow = rowOf(page, owner);
            await expect(ownerRow.getByRole('button')).toHaveCount(0);
            await expect(ownerRow).toContainText(
                'Only an owner can change an owner.',
            );

            // Another administrator: nothing to press, and why.
            const adminRow = rowOf(page, otherAdmin);
            await expect(adminRow.getByRole('button')).toHaveCount(0);
            await expect(adminRow).toContainText(
                'Only an owner can change an administrator.',
            );

            // An editor: disable only. No role dialog with nothing in it,
            // no reset; why the role cannot change is said instead.
            const editorRow = rowOf(page, editor);
            await expect(editorRow.getByRole('button')).toHaveCount(1);
            await expect(
                editorRow.getByRole('button', { name: /^Turn off/ }),
            ).toBeVisible();
            await expect(
                editorRow.getByRole('button', { name: /^Change role/ }),
            ).toHaveCount(0);
            await expect(editorRow).toContainText(
                'Only an owner can change someone’s role.',
            );

            // Herself: nothing here.
            await expect(rowOf(page, admin).getByRole('button')).toHaveCount(0);
            await expect(rowOf(page, admin)).toContainText(
                'You can change your own account under My account.',
            );

            expect(problems).toEqual([]);
        },
    );

    test('an action that fails while its question is open: the notice comes once the question has gone, where it is seen and read out', async ({
        page,
        request,
    }) => {
        const admin = await createPerson(request, { role: 'administrator' });
        const editor = await createPerson(request, {
            role: 'editor',
            name: 'Fay Failing',
        });

        await openPeopleAs(page, admin);
        await page.route(
            (url) => url.pathname.startsWith('/studio/people/'),
            async (route) => {
                if (route.request().method() === 'GET') {
                    await route.continue();

                    return;
                }

                await route.fulfill({
                    status: 500,
                    contentType: 'text/html',
                    body: '<!DOCTYPE html><title>Server Error</title>',
                });
            },
        );

        // Whether a dialog was still on the page when the notice came.
        await page.evaluate(() => {
            const seen: boolean[] = [];
            (
                window as unknown as { noticeUnderDialog: boolean[] }
            ).noticeUnderDialog = seen;
            new MutationObserver(() => {
                if (
                    document.querySelector('[data-test="visit-problem"]') &&
                    seen.length === 0
                ) {
                    seen.push(
                        document.querySelector(
                            '[role="alertdialog"], [role="dialog"]',
                        ) !== null,
                    );
                }
            }).observe(document.body, { childList: true, subtree: true });
        });

        const row = rowOf(page, editor);
        await row.getByRole('button', { name: /^Turn off/ }).click();
        const dialog = page.getByRole('alertdialog');
        await dialog
            .getByRole('button', { name: 'Turn off the account' })
            .click();

        const notice = page.locator('[data-test="visit-problem"]');
        await expect(notice).toBeVisible();
        await expect(notice).toHaveAttribute('role', 'alert');
        await expect(notice).toContainText('may not have gone through');
        // Shown only once the question had left: never put in the page the
        // dialog hid from assistive technology, nor under its veil.
        await expect(dialog).toHaveCount(0);
        expect(
            await page.evaluate(
                () =>
                    (window as unknown as { noticeUnderDialog: boolean[] })
                        .noticeUnderDialog,
            ),
        ).toEqual([false]);
        expect(
            await notice.evaluate(
                (element) => element.closest('[aria-hidden="true"]') === null,
            ),
        ).toBe(true);
        await expect(stateOf(page, editor)).toHaveText('Active');
    });

    test('disabling asks first, says Disabled, and turning back on says Active', async ({
        page,
        browser,
        request,
    }) => {
        const problems = watchForProblems(page);
        const admin = await createPerson(request, { role: 'administrator' });
        const editor = await createPerson(request, {
            role: 'editor',
            name: 'Dora Disable',
        });

        await openPeopleAs(page, admin);
        const row = rowOf(page, editor);
        await expect(stateOf(page, editor)).toHaveText('Active');

        // Asked first; "Cancel" changes nothing.
        await row.getByRole('button', { name: /^Turn off/ }).click();
        let dialog = page.getByRole('alertdialog');
        await expect(dialog).toContainText(
            'Dora Disable is signed out everywhere at once',
        );
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(stateOf(page, editor)).toHaveText('Active');

        await row.getByRole('button', { name: /^Turn off/ }).click();
        dialog = page.getByRole('alertdialog');
        await dialog
            .getByRole('button', { name: 'Turn off the account' })
            .click();
        await expect(stateOf(page, editor)).toHaveText('Turned off');
        await expect(
            page.getByText('Dora Disable’s account is turned off.'),
        ).toBeVisible();

        // She cannot sign in now.
        const hers = await freshPage(browser);
        await submitSignInFor(hers, editor);
        await expect(hers).toHaveURL(/\/login$/);
        await expect(
            hers.getByText(/email address or password is not right/).first(),
        ).toBeVisible();

        await row.getByRole('button', { name: /^Turn back on/ }).click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Turn it back on' })
            .click();
        await expect(stateOf(page, editor)).toHaveText('Active');

        expect(problems).toEqual([]);
        await hers.context().close();
    });

    test('after an owner resets her two-factor, the emailed link lets her set it up again', async ({
        page,
        browser,
        request,
    }) => {
        const problems = watchForProblems(page);
        const owner = await createPerson(request, { role: 'owner' });
        const editor = await createPerson(request, {
            role: 'editor',
            name: 'Rita Reset',
        });

        await openPeopleAs(page, owner);
        const row = rowOf(page, editor);
        await expect(row).toContainText('Second step for signing in is set up');

        const sent = Date.now() - 2_000;
        await row.getByRole('button', { name: /^Reset/ }).click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Reset their second step' })
            .click();
        await expect(row).toContainText(
            'Second step for signing in not set up yet. Their set-up link works until',
        );
        await expect(
            row.getByRole('button', { name: /new set-up link/ }),
        ).toBeVisible();

        const hers = await freshPage(browser);

        // Her password alone is not enough now.
        await submitSignInFor(hers, editor);
        await expect(hers).toHaveURL(/\/login$/);
        await expect(
            hers.getByText(/has not finished setting up how it signs in/),
        ).toBeVisible();

        // The link in her email, then her password.
        const text = await latestEmailTo(editor.email, /has been reset/, {
            after: sent,
        });
        await openSecretLink(hers, linkIn(text, '/set-up/'));
        await expectPath(hers, '/login');
        await expect(
            hers.getByText(/Now sign in with your email address/),
        ).toBeVisible();
        await hers.getByLabel('Email address').fill(editor.email);
        await hers.getByLabel('Password', { exact: true }).fill(password);
        await hers
            .getByRole('button', { name: 'Sign in', exact: true })
            .click();
        await setUpAuthenticator(hers);

        await page.reload();
        await expect(rowOf(page, editor)).toContainText(
            'Second step for signing in is set up',
        );

        expect(problems).toEqual([]);
        await hers.context().close();
    });

    test('a refused action says why above the list, and nothing changes', async ({
        page,
        browser,
        request,
    }) => {
        const problems = watchForProblems(page);
        const admin = await createPerson(request, { role: 'administrator' });
        const owner = await createPerson(request, { role: 'owner' });
        const editor = await createPerson(request, {
            role: 'editor',
            name: 'Rhea Refused',
        });

        // The administrator's People offers to turn the editor off...
        await openPeopleAs(page, admin);
        const row = rowOf(page, editor);
        await expect(
            row.getByRole('button', { name: /^Turn off/ }),
        ).toBeVisible();

        // ...but meanwhile an owner makes the editor an administrator, whom
        // only an owner may turn off.
        const owners = await freshPage(browser);
        const ownerProblems = watchForProblems(owners);
        await openPeopleAs(owners, owner);
        await rowOf(owners, editor)
            .getByRole('button', { name: /^Change/ })
            .click();
        const roleDialog = owners.getByRole('dialog');
        await roleDialog.getByRole('radio', { name: /^Administrator/ }).check();
        await roleDialog
            .getByRole('button', { name: 'Make them an administrator' })
            .click();
        await expect(rowOf(owners, editor)).toContainText('Administrator');

        await row.getByRole('button', { name: /^Turn off/ }).click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Turn off the account' })
            .click();

        // The server's reason, above the list; the person is still on.
        await expect(
            page.getByRole('alert').filter({ hasText: 'That was not done.' }),
        ).toContainText('Only an owner can change an administrator.');
        await expect(stateOf(page, editor)).toHaveText('Active');
        // And the list now shows what is true: nothing to offer.
        await expect(row.getByRole('button')).toHaveCount(0);

        expect(problems).toEqual([]);
        expect(ownerProblems).toEqual([]);
        await owners.context().close();
    });
});

type Scheme = 'light' | 'dark';

async function overflow(page: Page): Promise<number> {
    return page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
}

for (const scheme of ['light', 'dark'] as Scheme[]) {
    test(`People fits in ${scheme}`, async ({ page, request }, testInfo) => {
        test.setTimeout(90_000);
        mkdirSync(SHOTS, { recursive: true });
        await page.emulateMedia({ colorScheme: scheme });
        const problems = watchForProblems(page);
        const where = `${testInfo.project.name}-${scheme}`;

        const owner = await createPerson(request, { role: 'owner' });
        const long = await createPerson(request, {
            role: 'administrator',
            twoFactor: false,
            name: 'Bartholomew Featherstonehaugh-Cholmondeley of the Upper Studio',
        });
        const off = await createPerson(request, {
            role: 'editor',
            name: 'Zelda Switched-Off',
        });

        await openPeopleAs(page, owner);
        const disable = rowOf(page, off).getByRole('button', {
            name: /^Turn off/,
        });
        await disable.click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Turn off the account' })
            .click();
        await expect(stateOf(page, off)).toHaveText('Turned off');
        // Let the message go, so that it covers nothing in the pictures.
        await expect(page.locator('[data-sonner-toast]')).toHaveCount(0, {
            timeout: 15_000,
        });
        await page.evaluate(() => window.scrollTo(0, 0));
        await settle(page);

        expect(await overflow(page)).toBeLessThanOrEqual(0);
        const width = page.viewportSize()?.width ?? 0;

        for (const person of [owner, long, off]) {
            for (const button of await rowOf(page, person)
                .getByRole('button')
                .all()) {
                const box = await button.boundingBox();
                expect(box).not.toBeNull();
                expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual(
                    width,
                );
            }
        }

        await page.screenshot({ path: `${SHOTS}/people-${where}.png` });
        await rowOf(page, long).scrollIntoViewIfNeeded();
        await page.screenshot({ path: `${SHOTS}/people-rows-${where}.png` });

        await page
            .getByRole('heading', { name: 'Invite someone', level: 2 })
            .scrollIntoViewIfNeeded();
        await page.screenshot({ path: `${SHOTS}/people-invite-${where}.png` });

        await rowOf(page, long)
            .getByRole('button', { name: /^Change role/ })
            .click();
        await expect(page.getByRole('dialog')).toHaveCSS('opacity', '1');
        await settle(page);
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        await page.screenshot({ path: `${SHOTS}/people-role-${where}.png` });
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Cancel' })
            .click();

        await rowOf(page, long)
            .getByRole('button', { name: /^Reset/ })
            .click();
        await expect(page.getByRole('alertdialog')).toHaveCSS('opacity', '1');
        await settle(page);
        await page.screenshot({ path: `${SHOTS}/people-reset-${where}.png` });
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Cancel' })
            .click();

        expect(problems).toEqual([]);
    });
}
