import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from '@playwright/test';

/**
 * Signing in to the studio in browser tests.
 *
 * The accounts are listed once, in fixtures/accounts.json, which
 * database/seeders/BrowserTestingSeeder.php also reads to create them in the
 * isolated browser-testing instance (and nowhere else). The password there is
 * a throw-away, test-only value.
 *
 * Two ways in:
 *
 * - signInAs(page, role) signs in through the real sign-in form. Use it when
 *   signing in is what the test is about, or when the test signs out.
 * - test.use({ storageState: signedInAs(role) }) starts the test already
 *   signed in, with a session made once per run by global-setup.ts through
 *   the same form. Use it for everything else: the sign-in form allows five
 *   attempts a minute per address, so tests cannot each sign in afresh.
 *   Never sign out in such a test: the session is shared.
 *
 * Two-factor sign-in is not required yet. Work package 12 makes it required
 * and changes signInAs() to answer the code.
 */

export type Role = 'owner' | 'administrator' | 'editor';
export type AccountName = Role | 'disabled';

export type Account = {
    name: string;
    email: string;
    role: Role;
    roleLabel: string;
    disabled?: boolean;
};

type Fixtures = {
    password: string;
    accounts: Record<AccountName, Account>;
};

const fixtures = JSON.parse(
    readFileSync(
        join(import.meta.dirname, 'fixtures', 'accounts.json'),
        'utf8',
    ),
) as Fixtures;

export const roles: Role[] = ['owner', 'administrator', 'editor'];

export function account(name: AccountName): Account {
    return fixtures.accounts[name];
}

/** The test-only password of every fixture account. */
export const password = fixtures.password;

/** Where global-setup.ts keeps each role's signed-in session for this run. */
export function signedInAs(role: Role): string {
    const run = process.env.E2E_RUN_ID ?? 'local';

    return `storage/app/browser/runs/${run}/auth/${role}.json`;
}

/**
 * Fills in and sends the sign-in form. Does not check the outcome, so a
 * test can expect a refusal too.
 */
export async function submitSignIn(
    page: Page,
    name: AccountName,
): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(account(name).email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
}

/** Signs in through the real form and waits for studio Home. */
export async function signInAs(page: Page, role: Role): Promise<void> {
    await submitSignIn(page, role);
    await page.waitForURL(/\/studio$/);
}
