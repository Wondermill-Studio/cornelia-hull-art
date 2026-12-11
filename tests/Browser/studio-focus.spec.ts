import type { Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { createPiece, editUrl } from './artwork-support';
import { createPerson, openSetUpLink, signedInAs, test } from './auth';
import { uniqueTitle } from './saving';
import { settle, watchForProblems } from './support';

/**
 * Keyboard focus and the studio's frame (the design audit's AU-07, AU-24,
 * AU-31 and AU-06): a focused control is never wholly behind the bar an
 * editor keeps at the foot of the window; a dialog opened by state gives
 * the focus back to what opened it; the phone menu opens with the focus on
 * the menu itself; the sidebar's foot is in view on a short laptop screen;
 * a confirmation waits, saying so, for the server's answer; and a message
 * never sits on a dialog.
 */

const LAPTOP = { width: 1366, height: 768 };

type Stop = { name: string; covered: boolean };

/**
 * Tabs through the page from its top and says, for every stop, whether it
 * was wholly behind the save bar (or the top bar) when it took the focus.
 */
async function tabStops(page: Page, most = 140): Promise<Stop[]> {
    const stops: Stop[] = [];

    await page.locator('#main').focus();

    for (let pressed = 0; pressed < most; pressed++) {
        await page.keyboard.press('Tab');
        // A focus that scrolls the page takes a frame to settle.
        await page.evaluate(
            () =>
                new Promise((done) =>
                    requestAnimationFrame(() => requestAnimationFrame(done)),
                ),
        );

        const stop = await page.evaluate(() => {
            const active = document.activeElement;

            if (!(active instanceof HTMLElement) || active === document.body) {
                return null;
            }

            const bar = document.querySelector<HTMLElement>(
                '[data-slot="action-bar"]',
            );
            const top = document.querySelector<HTMLElement>('header.sticky');
            const box = active.getBoundingClientRect();
            const name =
                active.getAttribute('aria-label') ??
                active.textContent?.trim().slice(0, 40) ??
                active.tagName;

            if (bar?.contains(active) || top?.contains(active)) {
                return { name, covered: false, inBar: bar?.contains(active) };
            }

            // Wholly behind a bar: at its middle and at each corner, what
            // would take a press is the bar, not the control.
            const over = [bar, top].filter(
                (part): part is HTMLElement =>
                    part !== null &&
                    part !== undefined &&
                    getComputedStyle(part).display !== 'none',
            );
            const points = [
                [box.left + box.width / 2, box.top + box.height / 2],
                [box.left + 2, box.top + 2],
                [box.right - 2, box.top + 2],
                [box.left + 2, box.bottom - 2],
                [box.right - 2, box.bottom - 2],
            ];
            const hidden = (x: number, y: number) => {
                if (y < 0 || y > window.innerHeight) {
                    return true;
                }

                const there = document.elementFromPoint(x, y);

                return over.some((part) => part.contains(there));
            };

            return {
                name,
                covered:
                    box.height > 0 && points.every(([x, y]) => hidden(x, y)),
                inBar: false,
            };
        });

        if (stop === null) {
            break;
        }

        stops.push({ name: stop.name, covered: stop.covered });

        // The bar is the last thing in the form: past it, the page is done.
        if (stop.inBar) {
            break;
        }
    }

    return stops;
}

test.describe('as the owner', () => {
    test.use({ storageState: signedInAs('owner') });

    test('down the artwork editor and Site settings no focused control is behind the save bar', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'the laptop size');
        test.setTimeout(120_000);
        await page.setViewportSize(LAPTOP);

        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Tab stops'),
            status: 'published',
        });

        for (const path of [editUrl(piece.id), '/studio/site-settings']) {
            await page.goto(path);
            await settle(page);
            await expect(
                page.locator('[data-slot="action-bar"]').first(),
            ).toBeVisible();

            const stops = await tabStops(page);

            expect(stops.length, path).toBeGreaterThan(20);
            expect(
                stops.filter((stop) => stop.covered).map((stop) => stop.name),
                path,
            ).toEqual([]);
        }
    });

    test('a confirmation opened by state gives the focus back to its button', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name === 'tablet', 'two sizes are enough');
        const problems = watchForProblems(page);
        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Focus back'),
        });

        await page.goto(editUrl(piece.id));
        await settle(page);

        const open = page.getByRole('button', { name: 'Move to trash' });
        const dialog = page.getByRole('alertdialog');
        const cancel = dialog.getByRole('button', { name: 'Cancel' });

        // Escape.
        await open.focus();
        await page.keyboard.press('Enter');
        await expect(cancel).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(open).toBeFocused();

        // Cancel, with the keyboard and with the pointer.
        await page.keyboard.press('Enter');
        await expect(cancel).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(dialog).toBeHidden();
        await expect(open).toBeFocused();

        await open.click();
        await cancel.click();
        await expect(dialog).toBeHidden();
        await expect(open).toBeFocused();

        // The page did not move to find it.
        await expect(open).toBeInViewport();
        expect(problems).toEqual([]);
    });

    test('“Move to trash” waits for the answer with its dialog open, then the list says so', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'one size is enough');
        const problems = watchForProblems(page);
        const title = uniqueTitle(testInfo, 'Waits to go');
        const piece = await createPiece(request, { title });

        await page.goto(editUrl(piece.id));
        await settle(page);

        // Hold the server's answer back until the test lets it go.
        let release: () => void = () => {};
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        await page.route(`**/studio/artwork/${piece.id}`, async (route) => {
            if (route.request().method() === 'DELETE') {
                await held;
            }

            await route.continue();
        });

        await page.getByRole('button', { name: 'Move to trash' }).click();
        const dialog = page.getByRole('alertdialog');
        const confirm = dialog.getByRole('button', { name: 'Move to trash' });
        await confirm.click();

        // Still there, saying it is working, and nothing can be pressed
        // or dismissed meanwhile.
        await expect(confirm).toBeDisabled();
        await expect(confirm).toHaveAttribute('aria-busy', 'true');
        await expect(
            dialog.getByRole('button', { name: 'Cancel' }),
        ).toBeDisabled();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeVisible();

        release();
        await expect(page).toHaveURL(/\/studio\/artwork$/);
        await expect(dialog).toBeHidden();

        // The undo message has its sentence on a line of its own, wide
        // enough to read, with the buttons beneath it.
        const message = page
            .locator('[data-slot="undo-message"]')
            .filter({ hasText: `“${title}” was moved to the trash.` });
        await expect(message).toBeVisible();
        // Both measured in one look: the message is still sliding in.
        const laid = await message.evaluate((node) => {
            const sentence = node.querySelector('p')!.getBoundingClientRect();
            const undo = node.querySelector('button')!.getBoundingClientRect();
            const whole = node.getBoundingClientRect();

            return {
                sentenceWidth: sentence.width,
                undoBelow: undo.top >= sentence.bottom,
                fromFoot: window.innerHeight - whole.bottom,
            };
        });
        expect(laid.sentenceWidth).toBeGreaterThan(280);
        expect(laid.undoBelow).toBe(true);

        // No bar at the foot of the list: the message sits low, away
        // from the list's own buttons.
        await expect
            .poll(() =>
                message.evaluate(
                    (node) =>
                        window.innerHeight -
                        node.getBoundingClientRect().bottom,
                ),
            )
            .toBeLessThan(60);

        // The Trash by name under the list, with what is in it.
        const trash = page.locator('[data-test="artwork-trash-link"]');
        await expect(trash).toHaveText(/^Trash \((1 piece|\d+ pieces)\)$/);
        await trash.click();
        await expect(page).toHaveURL(/state=trash/);
        await expect(
            page
                .getByRole('list', { name: 'Pieces in the trash' })
                .getByText(title),
        ).toBeVisible();
        await expect(trash).toHaveCount(0);
        expect(problems).toEqual([]);
    });

    test('an undo message is never on top of a dialog', async ({
        page,
    }, testInfo) => {
        test.skip(testInfo.project.name === 'tablet', 'two sizes are enough');
        await page.goto('/studio/reference');

        await page
            .getByRole('button', { name: 'Show an undo message' })
            .click();
        const message = page.locator(
            '[data-sonner-toast] [data-slot="undo-message"]',
        );
        await expect(message).toBeVisible();

        // This screen keeps a bar at its foot: the message is above what
        // the bar holds.
        await expect
            .poll(() =>
                message.evaluate((node) => {
                    const foot = node.getBoundingClientRect().bottom;

                    return [
                        ...document.querySelectorAll(
                            '[data-slot="action-bar"] :is(button, a, [role="status"])',
                        ),
                    ].every((held) => held.getBoundingClientRect().top >= foot);
                }),
            )
            .toBe(true);

        await page.getByRole('button', { name: 'Move to trash…' }).click();
        const dialog = page.getByRole('alertdialog');
        await expect(dialog).toBeVisible();

        // Every button of the dialog can be pressed at its own middle:
        // whatever lies there is the button, not the message.
        for (const button of await dialog.getByRole('button').all()) {
            expect(await isOnTop(button)).toBe(true);
        }

        // And at the message's own middle lies the dialog or its veil.
        expect(await isOnTop(message)).toBe(false);

        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(dialog).toBeHidden();
        await expect.poll(() => isOnTop(message)).toBe(true);
    });

    test('the sidebar keeps the account, the site and signing out in view on a short screen', async ({
        page,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'the laptop layout');

        for (const size of [LAPTOP, { width: 1280, height: 720 }]) {
            await page.setViewportSize(size);
            await page.goto('/studio');
            await settle(page);

            const menu = page.getByRole('navigation', { name: 'Studio' });

            for (const name of ['My account', 'View the site']) {
                await expect(
                    menu.getByRole('link', { name }),
                    `${name} at ${size.height}`,
                ).toBeInViewport({ ratio: 1 });
            }

            await expect(
                menu.getByRole('button', { name: 'Sign out' }),
                `Sign out at ${size.height}`,
            ).toBeInViewport({ ratio: 1 });
        }

        // At 1366 by 768 the whole menu is in view too, with nothing to
        // scroll for.
        await page.setViewportSize(LAPTOP);
        await page.goto('/studio');
        await expect(
            page
                .getByRole('navigation', { name: 'Studio' })
                .getByRole('link', { name: 'Activity' }),
        ).toBeInViewport({ ratio: 1 });
    });

    test('the phone menu opens with the focus on the menu, and Tab goes to its first link', async ({
        page,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'mobile', 'phone only');

        await page.goto('/studio');
        await page.getByRole('button', { name: 'Menu' }).click();

        const sheet = page.getByRole('dialog');
        await expect(sheet).toBeVisible();
        await expect(sheet).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(sheet.getByRole('link', { name: 'Home' })).toBeFocused();

        await page.keyboard.press('Escape');
        await expect(sheet).toBeHidden();
        await expect(page.getByRole('button', { name: 'Menu' })).toBeFocused();
    });
});

/** Whether a press at the element's middle would land on it. */
function isOnTop(element: Locator): Promise<boolean> {
    return element.evaluate((node) => {
        const box = node.getBoundingClientRect();
        const there = document.elementFromPoint(
            box.left + box.width / 2,
            box.top + box.height / 2,
        );

        return there !== null && (node === there || node.contains(there));
    });
}

test.describe('as an administrator', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('a name and role that take two lines still leave the whole menu in view at 1366 by 768', async ({
        page,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'the laptop layout');

        await page.setViewportSize(LAPTOP);
        await page.goto('/studio');
        await settle(page);

        const menu = page.getByRole('navigation', { name: 'Studio' });

        // The case this is about: the role is on a line of its own under
        // the name.
        const lines = await menu
            .locator('[data-test="signed-in-person"]')
            .evaluate((block) => {
                const [name, role] = [...block.querySelectorAll('p')].map(
                    (line) => line.getBoundingClientRect(),
                );

                return { nameFoot: name.bottom, roleTop: role.top };
            });
        expect(lines.roleTop).toBeGreaterThanOrEqual(lines.nameFoot);

        // Every row is whole, and the menu has nothing to scroll for.
        for (const name of ['Home', 'Activity', 'My account']) {
            await expect(
                menu.getByRole('link', { name, exact: true }),
                name,
            ).toBeInViewport({ ratio: 1 });
        }

        await expect(
            menu.getByRole('button', { name: 'Sign out' }),
        ).toBeInViewport({ ratio: 1 });

        const hidden = await menu
            .getByRole('link', { name: 'Activity' })
            .evaluate((link) => {
                const scroller = link.closest('ul')!.parentElement!;

                return scroller.scrollHeight - scroller.clientHeight;
            });
        expect(hidden).toBeLessThanOrEqual(0);
    });
});

test.describe('the sign-in page', () => {
    test('is one landmark, and Tab goes down it in the order it is read', async ({
        page,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'one size is enough');

        await page.goto('/login');
        await expect(page.getByRole('main')).toBeVisible();
        await expect(
            page.locator('[tabindex]:not([tabindex="-1"])'),
        ).toHaveCount(0);

        const email = page.getByLabel('Email address');
        await expect(email).toBeFocused();

        const password = page.getByLabel('Password', { exact: true });
        await page.keyboard.press('Tab');
        await expect(password).toBeFocused();

        // "Show password" by keyboard: one name, pressed or not.
        const show = page.getByRole('button', { name: 'Show password' });
        await page.keyboard.press('Tab');
        await expect(show).toBeFocused();
        await expect(show).toHaveAttribute('aria-pressed', 'false');
        await password.fill('not-her-password');
        await show.focus();
        await page.keyboard.press('Enter');
        await expect(show).toHaveAttribute('aria-pressed', 'true');
        await expect(password).toHaveAttribute('type', 'text');
        await page.keyboard.press('Enter');
        await expect(password).toHaveAttribute('type', 'password');

        await page.keyboard.press('Tab');
        await expect(
            page.getByRole('link', { name: 'Forgot your password?' }),
        ).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(
            page.getByRole('button', { name: 'Sign in', exact: true }),
        ).toBeFocused();

        // Going back from Email, nothing of the form is skipped to.
        await email.focus();
        await page.keyboard.press('Shift+Tab');
        await expect(page.locator(':focus')).not.toHaveAttribute(
            'data-test',
            'login-button',
        );
    });

    test('arriving from a set-up link, the message stands above the form', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name === 'tablet', 'two sizes are enough');
        const person = await createPerson(request, { twoFactor: false });

        await openSetUpLink(page, person.setUpUrl);

        const message = page.locator('[data-test="arrival-message"]');
        await expect(message).toHaveText(/Now sign in with your email address/);
        await expect(message).toHaveAttribute('role', 'status');
        await expect(message).toBeInViewport({ ratio: 1 });

        const said = await message.boundingBox();
        const email = await page.getByLabel('Email address').boundingBox();
        expect((said?.y ?? 0) + (said?.height ?? 0)).toBeLessThanOrEqual(
            email?.y ?? 0,
        );
    });
});
