import { mkdirSync } from 'node:fs';
import type { BrowserContext, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import type { Person } from './auth';
import {
    answerTwoFactorChallenge,
    createPerson,
    openSetUpLink,
    submitSignInFor,
    test,
} from './auth';
import { settle, watchForProblems } from './support';
import { totp } from './totp';

/**
 * Account security (work package 12; D-065, D-007, D-088): setting up a
 * second factor, trusting a device, revoking it, and passkeys, through the
 * real screens. Each test makes a person of its own (createPerson), so it
 * neither shares the fixture accounts' sign-in limit nor their codes.
 *
 * No trace, screenshot or video is kept on failure here: these pages show
 * set-up keys and recovery codes and carry the trusted-device cookie, and
 * none of that may end up in test artifacts. (They are this instance's
 * throw-away values, but the rule is kept all the same.) The fit check
 * screenshots only screens that show none of them.
 */
test.use({ trace: 'off', screenshot: 'off', video: 'off' });

const SHOTS = 'storage/app/browser/screenshots';

function trustedCookie(
    cookies: Awaited<ReturnType<BrowserContext['cookies']>>,
) {
    return cookies.find((cookie) => cookie.name.endsWith('_trusted_device'));
}

async function signOut(page: Page): Promise<void> {
    await page
        .getByRole('navigation', { name: 'Studio' })
        .getByRole('button', { name: 'Sign out' })
        .click();
    await expect(page).not.toHaveURL(/\/studio/);
    // Signing out lands on the public home page, which the studio's pages
    // load in full (its asset version names the site's theme): let it and
    // its scenery finish loading before going on, so nothing is cut short.
    // (The browser-testing instance has no dev server holding a connection
    // open, so the network does go quiet.)
    await page.waitForLoadState('networkidle');
}

async function trustedDevicesOf(
    page: Page,
    person: Person,
): Promise<unknown[]> {
    const response = await page.request.get(
        `/e2e/fixtures/people/${person.id}/trusted-devices`,
    );

    return (await response.json()) as unknown[];
}

test.describe('journeys', () => {
    // Several sign-ins each, some waiting for a fresh code.
    test.describe.configure({ timeout: 90_000 });

    test.beforeEach(({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'desktop',
            'one viewport is enough',
        );
    });

    test('a person without a second factor sets up the app before anything else', async ({
        page,
        request,
    }) => {
        // The wrong code below is refused on purpose.
        const problems = watchForProblems(page, {
            expected: [
                {
                    status: 422,
                    path: '/user/confirmed-two-factor-authentication',
                },
            ],
        });
        const person = await createPerson(request, { twoFactor: false });

        await openSetUpLink(page, person.setUpUrl);
        await submitSignInFor(page, person);
        await expect(page).toHaveURL(/\/studio\/secure-your-account$/);
        await expect(
            page.getByRole('heading', {
                level: 1,
                name: 'Set up a second step for signing in',
            }),
        ).toBeVisible();
        // No menu: nothing else in the studio is reachable.
        await expect(
            page.getByRole('navigation', { name: 'Studio' }),
        ).toHaveCount(0);
        await page.goto('/studio/pages');
        await expect(page).toHaveURL(/\/studio\/secure-your-account$/);

        await page
            .getByRole('button', { name: /Use an authenticator app/ })
            .click();
        await expect(
            page.getByRole('img', { name: /square code/ }).locator('svg'),
        ).toBeVisible();
        const key =
            (
                await page.locator('[data-test="setup-key"]').textContent()
            )?.trim() ?? '';
        expect(key).toMatch(/^[A-Z2-7]{16,}$/);

        await page.getByRole('button', { name: 'Next' }).click();
        await page.locator('input[name="code"]').fill('000000');
        await page.getByRole('button', { name: 'Check the code' }).click();
        await expect(page.getByText(/That code did not work/)).toBeVisible();

        await page.locator('input[name="code"]').fill(totp(key));
        await page.getByRole('button', { name: 'Check the code' }).click();

        const codes = page.locator('[data-test="recovery-codes"] li');
        await expect(codes).toHaveCount(8);
        const finish = page.getByRole('button', { name: 'Finish' });
        await expect(finish).toBeDisabled();
        await page
            .getByLabel('I have kept my recovery codes somewhere safe')
            .check();
        await finish.click();

        await expect(page).toHaveURL(/\/studio$/);
        await expect(
            page.getByRole('navigation', { name: 'Studio' }),
        ).toBeVisible();
        await page.goto('/studio/secure-your-account');
        await expect(page).toHaveURL(/\/studio$/);
        expect(problems).toEqual([]);
    });

    test(
        'a trusted device skips the code until she stops trusting it',
        { tag: '@gate' },
        async ({ page, context, browser, request, browserName }) => {
            test.skip(
                browserName === 'webkit',
                'the cookie that marks a trusted device is Secure, and WebKit keeps a Secure cookie only over HTTPS (Chromium and Firefox also keep it for http://localhost, where these tests run); needs real Safari on an HTTPS site',
            );
            const person = await createPerson(request);
            const key = person.totpSecret ?? '';

            // First sign-in: password, then the code, trusting this device.
            await submitSignInFor(page, person);
            await answerTwoFactorChallenge(page, key, { trust: true });
            await expect(page).toHaveURL(/\/studio$/);

            // The cookie, as the browser holds it. Its value is never read.
            const cookie = trustedCookie(await context.cookies());
            expect(cookie === undefined).toBe(false);
            expect(cookie?.name.startsWith('__Host-')).toBe(true);
            expect(cookie?.httpOnly).toBe(true);
            expect(cookie?.secure).toBe(true);
            expect(cookie?.sameSite).toBe('Strict');
            expect(cookie?.path).toBe('/');
            expect(cookie?.domain).toBe('localhost');
            expect(await trustedDevicesOf(page, person)).toHaveLength(1);

            // Signed out and in again here: the password is enough.
            await signOut(page);
            await submitSignInFor(page, person);
            await expect(page).toHaveURL(/\/studio$/);

            // Another browser is asked for the code.
            const other = await browser.newContext();
            const otherPage = await other.newPage();
            await submitSignInFor(otherPage, person);
            await expect(otherPage).toHaveURL(/\/two-factor-challenge$/);
            await answerTwoFactorChallenge(otherPage, key);
            await expect(otherPage).toHaveURL(/\/studio$/);
            expect(trustedCookie(await other.cookies())).toBeUndefined();
            await other.close();

            // She stops trusting this device.
            await page.goto('/studio/account/trusted-devices');
            const list = page.getByRole('list', { name: 'Trusted devices' });
            await expect(list.getByText('This device')).toBeVisible();
            await list.getByRole('button', { name: /^Stop trusting/ }).click();
            await page
                .getByRole('alertdialog')
                .getByRole('button', { name: 'Stop trusting it' })
                .click();
            await expect(page.getByText('No trusted devices')).toBeVisible();
            expect(await trustedDevicesOf(page, person)).toEqual([]);
            expect(trustedCookie(await context.cookies())).toBeUndefined();

            // Now the code is asked for again.
            await signOut(page);
            await submitSignInFor(page, person);
            await expect(page).toHaveURL(/\/two-factor-challenge$/);
        },
    );

    test('a passkey is set up and then signs in with no password and no code', async ({
        page,
        context,
        request,
        browserName,
    }) => {
        test.skip(
            browserName !== 'chromium',
            "the virtual authenticator is part of Chromium's DevTools protocol; Playwright has none for Firefox or WebKit (make e2e-browsers)",
        );
        // Signing out goes to the public home page: Inertia is told to load
        // it in full (409), as for any visit between the studio and the site.
        const problems = watchForProblems(page, {
            expected: [{ status: 409, path: '/' }],
        });
        const cdp = await context.newCDPSession(page);
        await cdp.send('WebAuthn.enable');
        await cdp.send('WebAuthn.addVirtualAuthenticator', {
            options: {
                protocol: 'ctap2',
                transport: 'internal',
                hasResidentKey: true,
                hasUserVerification: true,
                isUserVerified: true,
                automaticPresenceSimulation: true,
            },
        });
        const person = await createPerson(request, { twoFactor: false });

        await openSetUpLink(page, person.setUpUrl);
        await submitSignInFor(page, person);
        await expect(page).toHaveURL(/\/studio\/secure-your-account$/);
        await page
            .getByRole('button', { name: /Use a passkey \(recommended\)/ })
            .click();
        await expect(
            page.getByLabel('A name for this passkey'),
        ).not.toHaveValue('');
        await page.getByRole('button', { name: 'Make a passkey' }).click();
        await expect(page).toHaveURL(/\/studio$/);

        // The only second step she has: it cannot be removed.
        await page.goto('/studio/account/passkeys');
        await expect(
            page.getByRole('list', { name: 'Passkeys' }).getByRole('listitem'),
        ).toHaveCount(1);
        await expect(page.locator('[data-test="only-factor"]')).toBeVisible();
        await expect(page.getByRole('button', { name: /^Remove/ })).toHaveCount(
            0,
        );

        // Signing in with it: no password, no code.
        await signOut(page);
        await page.goto('/login');
        await page
            .getByRole('button', { name: 'Sign in with a passkey' })
            .click();
        await expect(page).toHaveURL(/\/studio$/);
        await expect(page).not.toHaveURL(/two-factor/);

        // Her password alone does not let her in.
        await signOut(page);
        await submitSignInFor(page, person);
        await expect(page.getByText(/signs in with a passkey/)).toBeVisible();
        await expect(page).toHaveURL(/\/login$/);
        expect(problems).toEqual([]);
    });

    test('the app page, new recovery codes and a change of email', async ({
        page,
        request,
    }) => {
        const problems = watchForProblems(page);
        const person = await createPerson(request);

        await submitSignInFor(page, person);
        await answerTwoFactorChallenge(page, person.totpSecret ?? '');
        await expect(page).toHaveURL(/\/studio$/);

        // The app is her only second step: it cannot be turned off.
        await page.goto('/studio/account/two-factor');
        await expect(page.locator('[data-test="only-factor"]')).toBeVisible();
        await expect(
            page.getByRole('button', { name: /Turn off the app/ }),
        ).toHaveCount(0);

        await page
            .getByRole('button', { name: 'Make new recovery codes…' })
            .click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Make new codes' })
            .click();
        const codes = page.locator('[data-test="recovery-codes"] li');
        await expect(codes).toHaveCount(8);
        await expect(codes.first()).not.toHaveText(person.recoveryCodes[0]);

        // The email address: nothing changes until the new one is confirmed.
        await page.goto('/studio/account/profile');
        await expect(page.locator('[data-test="current-email"]')).toContainText(
            person.email,
        );
        await page.getByRole('link', { name: 'Change email address' }).click();
        await expect(page).toHaveURL(/\/studio\/account\/email$/);
        await page
            .getByLabel('New email address')
            .fill('new-address@studio.e2e.test');
        await page.getByRole('button', { name: 'Send the link' }).click();
        const pending = page.locator('[data-test="pending-email"]');
        await expect(pending).toContainText('new-address@studio.e2e.test');
        await expect(
            page.getByText(`You sign in with ${person.email}`),
        ).toBeVisible();

        await pending
            .getByRole('button', { name: 'Cancel the change…' })
            .click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Cancel the change' })
            .click();
        await expect(pending).toHaveCount(0);
        expect(problems).toEqual([]);
    });

    test('without passkey support the set-up offers the app and says why', async ({
        browser,
        request,
    }) => {
        const context = await browser.newContext();
        await context.addInitScript(() => {
            // A browser without WebAuthn.
            delete (window as { PublicKeyCredential?: unknown })
                .PublicKeyCredential;
        });
        const page = await context.newPage();
        const problems = watchForProblems(page);
        const person = await createPerson(request, { twoFactor: false });

        await page.goto('/login');
        await expect(
            page.getByRole('button', { name: 'Sign in with a passkey' }),
        ).toHaveCount(0);

        await openSetUpLink(page, person.setUpUrl);
        await submitSignInFor(page, person);
        await expect(page).toHaveURL(/\/studio\/secure-your-account$/);
        await expect(
            page.getByRole('button', { name: /Use a passkey/ }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: /Use an authenticator app/ }),
        ).toBeVisible();
        await expect(
            page.getByText('This browser cannot make passkeys'),
        ).toBeVisible();
        expect(problems).toEqual([]);
        await context.close();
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
    test(`Trusted devices and the set-up screen fit in ${scheme}`, async ({
        page,
        browser,
        request,
    }, testInfo) => {
        mkdirSync(SHOTS, { recursive: true });
        await page.emulateMedia({ colorScheme: scheme });
        const problems = watchForProblems(page);
        const where = `${testInfo.project.name}-${scheme}`;

        // A list long enough, with a label long enough, to push on the rows.
        const person = await createPerson(request, {
            trustedDevices: [
                'Chrome on Windows',
                'A browser with an unusually long name on the laptop in the studio upstairs',
                'Safari on iPhone',
            ],
        });
        await submitSignInFor(page, person);
        await answerTwoFactorChallenge(page, person.totpSecret ?? '');
        await expect(page).toHaveURL(/\/studio$/);

        await page.goto('/studio/account/trusted-devices');
        await settle(page);
        await expect(
            page.getByRole('heading', { level: 2, name: 'Trusted devices' }),
        ).toBeVisible();
        const rows = page
            .getByRole('list', { name: 'Trusted devices' })
            .getByRole('listitem');
        await expect(rows).toHaveCount(3);
        // Every button within the width of the window.
        const width = page.viewportSize()?.width ?? 0;
        for (const button of await page
            .getByRole('button', { name: /^Stop trusting/ })
            .all()) {
            const box = await button.boundingBox();
            expect(box).not.toBeNull();
            expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual(
                width,
            );
        }
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        await page.screenshot({
            path: `${SHOTS}/trusted-devices-${where}.png`,
            fullPage: true,
        });

        // The set-up screen of a person who has no second factor yet.
        const fresh = await createPerson(request, { twoFactor: false });
        const setUp = await browser.newContext({ colorScheme: scheme });

        {
            const setUpPage = await setUp.newPage();
            await openSetUpLink(setUpPage, fresh.setUpUrl);
            await submitSignInFor(setUpPage, fresh);
            await expect(setUpPage).toHaveURL(/\/studio\/secure-your-account$/);
            await settle(setUpPage);
            expect(await overflow(setUpPage)).toBeLessThanOrEqual(0);
            await setUpPage.screenshot({
                path: `${SHOTS}/secure-account-${where}.png`,
                fullPage: true,
            });

            // The app step shows a key: checked for fit, never photographed.
            await setUpPage
                .getByRole('button', { name: /Use an authenticator app/ })
                .click();
            await expect(
                setUpPage.locator('[data-test="setup-key"]'),
            ).not.toHaveText('…');
            expect(await overflow(setUpPage)).toBeLessThanOrEqual(0);
            await setUp.close();
        }

        // The challenge screen, with its trust choice (no code typed).
        await page.context().clearCookies();
        await submitSignInFor(page, person);
        await expect(page).toHaveURL(/\/two-factor-challenge$/);
        await settle(page);
        await expect(
            page.getByRole('checkbox', {
                name: /Trust this device for 90 days/,
            }),
        ).toBeVisible();
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        await page.screenshot({
            path: `${SHOTS}/two-factor-challenge-${where}.png`,
            fullPage: true,
        });

        expect(problems).toEqual([]);
    });
}
