import { expect } from '@playwright/test';
import { signedInAs, test } from './auth';
import {
    fields,
    sendUntilTaken,
    thanks,
    transitionsPlayed,
    visitor,
} from './contact-support';
import { settle, watchForProblems } from './support';

/**
 * The Contact page's form and the studio's Messages screen (D-146, D-150),
 * on every viewport: a message sent with the keyboard alone, a refused form
 * that keeps what was typed, the thank-you, asking about a piece from its
 * page, and the message read and marked as answered in the studio.
 *
 * Each test writes as a visitor of its own. The email to the studio is in
 * public-contact-mail.spec.ts, which needs the site's settings.
 */

const piece = { slug: 'heron-at-first-light', title: 'Heron at First Light' };

test.describe('a visitor', () => {
    test('sends a message with the keyboard alone', async ({
        page,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const who = visitor(testInfo);

        await page.goto('/contact');
        await settle(page);

        await expect(page).toHaveTitle('Contact · Cornelia Hull');
        await expect(
            page.getByRole('heading', { level: 1, name: 'Contact' }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { level: 2, name: 'Send a message' }),
        ).toBeVisible();

        const form = fields(page);
        const played = await transitionsPlayed(page);

        // Each field has its label; Tab goes name, email, message, Send,
        // and never to the field that is not for people.
        await form.name.focus();
        await page.keyboard.type(who.name);
        await page.keyboard.press('Tab');
        await expect(form.email).toBeFocused();
        await page.keyboard.type(who.email);
        await page.keyboard.press('Tab');
        await expect(form.message).toBeFocused();
        await page.keyboard.type('A question typed by keyboard.');
        await page.keyboard.press('Tab');
        await expect(form.send).toBeFocused();

        // (Asked to send again, the keyboard is on the words that say so:
        // the helper goes back to Send, as Tab would.)
        await sendUntilTaken(page, async () => {
            await form.send.focus();
            await page.keyboard.press('Enter');
        });

        // The thank-you takes the form's place, is announced, and has the
        // keyboard; the page did not change, so no transition played.
        await expect(thanks(page)).toBeFocused();
        await expect(page.getByRole('status')).toContainText(
            'Thank you. Your message has been sent.',
        );
        await expect(form.send).toHaveCount(0);
        await expect(form.name).toHaveCount(0);
        await expect(page).toHaveURL(/\/contact$/);
        expect(await transitionsPlayed(page)).toBe(played);

        // It is said once: the page loaded again has the form, empty.
        await page.reload();
        await expect(thanks(page)).toHaveCount(0);
        await expect(form.name).toHaveValue('');
        await expect(form.message).toHaveValue('');

        expect(problems).toEqual([]);
    });

    test('is told what to put right, and keeps what was typed', async ({
        page,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const who = visitor(testInfo);

        await page.goto('/contact');
        await settle(page);

        const form = fields(page);
        const played = await transitionsPlayed(page);

        // Nothing at all: each field says what it needs, and the first has
        // the keyboard.
        await form.send.click();
        await expect(form.name).toBeFocused();
        await expect(form.name).toHaveAttribute('aria-invalid', 'true');
        await expect(form.name).toHaveAccessibleDescription(/your name/i);
        await expect(form.email).toHaveAttribute('aria-invalid', 'true');
        await expect(form.message).toHaveAttribute('aria-invalid', 'true');

        // An address that is not one: the rest is kept as typed.
        await form.name.fill(who.name);
        await form.email.fill('not an address');
        await form.message.fill(who.message);
        await form.send.click();

        await expect(form.email).toBeFocused();
        await expect(form.email).toHaveAttribute('aria-invalid', 'true');
        await expect(form.email).toHaveAccessibleDescription(/email address/i);
        await expect(form.name).not.toHaveAttribute('aria-invalid', 'true');
        await expect(form.name).toHaveValue(who.name);
        await expect(form.email).toHaveValue('not an address');
        await expect(form.message).toHaveValue(who.message);
        await expect(thanks(page)).toHaveCount(0);
        expect(await transitionsPlayed(page)).toBe(played);

        // Put right, it is sent.
        await form.email.fill(who.email);
        await sendUntilTaken(page);
        await expect(thanks(page)).toBeFocused();

        // "Send another message" brings an empty form back.
        await page.getByRole('link', { name: 'Send another message' }).click();
        await expect(form.name).toHaveValue('');
        await expect(thanks(page)).toHaveCount(0);

        expect(problems).toEqual([]);
    });

    test('asks about a piece from its page', async ({ page }, testInfo) => {
        const problems = watchForProblems(page);
        const who = visitor(testInfo, 'Asker');

        await page.goto(`/artwork/${piece.slug}`);
        await settle(page);

        await page.getByRole('link', { name: 'Ask about this piece' }).click();
        await expect(page).toHaveURL(
            new RegExp(`/contact\\?piece=${piece.slug}$`),
        );
        await expect(
            page.getByRole('heading', {
                level: 2,
                name: 'Ask about this piece',
            }),
        ).toBeVisible();

        // The piece is shown, whole, with a way back to it and a way to
        // write about something else.
        const asked = page.locator('[data-test="asked-piece"]');
        await expect(asked).toContainText('Your message is about');
        await expect(
            asked.getByRole('link', { name: piece.title }),
        ).toHaveAttribute('href', `/artwork/${piece.slug}`);
        await expect(asked.locator('img')).toBeVisible();
        await expect(
            asked.getByRole('button', { name: 'Not about this piece' }),
        ).toBeVisible();

        const form = fields(page);
        await form.name.fill(who.name);
        await form.email.fill(who.email);
        await form.message.fill(who.message);
        await sendUntilTaken(page);

        // Thanked on the same page, beside the piece, with a way back to it.
        await expect(thanks(page)).toBeFocused();
        await expect(page).toHaveURL(
            new RegExp(`/contact\\?piece=${piece.slug}$`),
        );
        await page
            .getByRole('link', { name: `Back to ${piece.title}` })
            .click();
        await expect(
            page.getByRole('heading', { level: 1, name: piece.title }),
        ).toBeVisible();

        expect(problems).toEqual([]);
    });

    test('is shown no piece for an address that names none', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        // A draft among the samples, and a name that was never a piece:
        // both are the plain form.
        for (const slug of ['never-was-a-piece', 'draft-otter']) {
            await page.goto(`/contact?piece=${slug}`);
            await expect(
                page.getByRole('heading', { level: 2, name: 'Send a message' }),
            ).toBeVisible();
            await expect(page.locator('[data-test="asked-piece"]')).toHaveCount(
                0,
            );
        }

        expect(problems).toEqual([]);
    });
});

test.describe('in the studio', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('a message about a piece is read and marked as answered', async ({
        page,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const who = visitor(testInfo, 'Studio');

        // The visitor's side, through the real form.
        await page.goto(`/contact?piece=${piece.slug}`);
        const form = fields(page);
        await form.name.fill(who.name);
        await form.email.fill(who.email);
        await form.message.fill(who.message);
        await sendUntilTaken(page);

        // The studio's home says a message is waiting, and leads to them.
        await page.goto('/studio');
        const waiting = page.locator('[data-test="home-messages"]');
        await expect(waiting).toContainText(/waiting for an answer/i);
        await waiting.getByRole('link').click();
        await expect(page).toHaveURL(/\/studio\/messages\?show=waiting$/);

        await expect(
            page.getByRole('heading', { level: 1, name: 'Messages' }),
        ).toBeVisible();
        await expect(page.locator('[data-test="waiting-count"]')).toContainText(
            /waiting for an answer/i,
        );

        const row = page
            .getByRole('list', { name: 'Messages' })
            .getByRole('listitem')
            .filter({ hasText: who.name });
        await expect(row).toContainText('Waiting for an answer');
        await expect(row).toContainText(`About “${piece.title}”`);
        await row.getByRole('link').first().click();

        // The message, as plain text, with the visitor and the piece.
        await expect(
            page.getByRole('heading', {
                level: 1,
                name: `Message from ${who.name}`,
            }),
        ).toBeVisible();
        await expect(page.getByText(who.email)).toBeVisible();
        await expect(page.locator('[data-test="inquiry-message"]')).toHaveText(
            who.message,
        );
        await expect(
            page.getByRole('link', { name: piece.title }),
        ).toHaveAttribute('href', /\/studio\/artwork\/\d+/);
        await expect(
            page.getByRole('link', { name: 'Answer by email' }),
        ).toHaveAttribute(
            'href',
            new RegExp(`^mailto:${encodeURIComponent(who.email)}\\?subject=`),
        );

        // The address can be copied too, as on orders and requests, for
        // when the link above opens nothing (AU-40). The clipboard itself
        // is stood in for: a headless browser has none to speak of.
        await page.evaluate(() => {
            Object.defineProperty(navigator, 'clipboard', {
                configurable: true,
                value: {
                    writeText: async (text: string) => {
                        (window as unknown as { copied?: string }).copied =
                            text;
                    },
                },
            });
        });
        await page
            .getByRole('button', { name: 'Copy the email address' })
            .click();
        await expect(page.getByRole('main')).toContainText(
            'The email address is copied.',
        );
        expect(
            await page.evaluate(
                () => (window as unknown as { copied?: string }).copied,
            ),
        ).toBe(who.email);

        // Answered, and taken back.
        await page.getByRole('button', { name: 'Mark as answered' }).click();
        await expect(
            page.getByRole('button', { name: 'Mark as not answered' }),
        ).toBeVisible();
        await expect(page.getByRole('main')).toContainText('Answered');

        await page.getByRole('link', { name: 'All messages' }).click();
        await expect(row).toContainText('Answered');
        await expect(row).not.toContainText('Waiting for an answer');

        await row.getByRole('link').first().click();
        await page
            .getByRole('button', { name: 'Mark as not answered' })
            .click();
        await expect(
            page.getByRole('button', { name: 'Mark as answered' }),
        ).toBeVisible();

        expect(problems).toEqual([]);
    });
});

test.describe('an editor', () => {
    test.use({ storageState: signedInAs('editor') });

    test('is not offered visitors’ messages', async ({ page }) => {
        const problems = watchForProblems(page, {
            expected: [{ status: 403, path: '/studio/messages' }],
        });

        await page.goto('/studio');
        await expect(
            page.getByRole('heading', { level: 1 }).first(),
        ).toBeVisible();
        await expect(page.locator('[data-test="home-messages"]')).toHaveCount(
            0,
        );
        await expect(page.locator('a[href="/studio/messages"]')).toHaveCount(0);

        const refused = await page.goto('/studio/messages');
        expect(refused?.status()).toBe(403);

        expect(problems).toEqual([]);
    });
});
