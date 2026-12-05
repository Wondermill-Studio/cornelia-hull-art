import { expect, test } from '@playwright/test';
import { signedInAs } from './auth';

/**
 * The shared studio parts, exercised on /studio/reference. Behaviour does
 * not depend on the viewport, so these run on the desktop project only.
 */
test.use({ storageState: signedInAs('editor') });

test.beforeEach(({ page: _page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'one viewport is enough');
});

test('SaveState announces each change politely, in the same place', async ({
    page,
}) => {
    await page.goto('/studio/reference');

    const bar = page.getByRole('region', { name: 'Saving' });
    const status = bar.getByRole('status');
    await expect(status).toHaveAttribute('aria-live', 'polite');
    await expect(status).toHaveText('Saved');
    const before = await status.elementHandle();

    await page.getByRole('button', { name: 'Show “Not saved yet”' }).click();
    await expect(status).toHaveText('Not saved yet');
    await expect(bar.getByRole('button', { name: 'Try now' })).toBeVisible();

    await page.getByRole('button', { name: "Show “Couldn't save”" }).click();
    await expect(status).toHaveText("Couldn't save");

    // Try now starts saving again, then it is saved.
    await bar.getByRole('button', { name: 'Try now' }).click();
    await expect(status).toHaveText('Saving…');
    await expect(status).toHaveText('Saved');
    await expect(bar.getByRole('button', { name: 'Try now' })).toHaveCount(0);

    // The live region was never replaced, only its words, so screen readers
    // announce every change.
    expect(
        await status.evaluate(
            (element, original) => element === original,
            before,
        ),
    ).toBe(true);
});

test('a Field ties its label, hint and error to the control', async ({
    page,
}) => {
    await page.goto('/studio/reference');

    const title = page.getByLabel('Title');
    await expect(title).toHaveAccessibleDescription(
        'As it should appear on the site.',
    );
    await expect(title).not.toHaveAttribute('aria-invalid', 'true');

    const price = page.getByLabel('Price');
    await expect(price).toHaveAttribute('aria-invalid', 'true');
    await expect(price).toHaveAccessibleDescription(
        /The price must be a number, such as 120\..*In dollars/,
    );

    await expect(page.getByLabel('Email address (required)')).toHaveAttribute(
        'aria-required',
        'true',
    );
    await expect(page.getByLabel('Year (optional)')).toBeVisible();
});

test('ConfirmDialog starts on the safe choice, and an undo message follows', async ({
    page,
}) => {
    await page.goto('/studio/reference');

    const open = page.getByRole('button', { name: 'Move to trash…' });

    // Escape and Cancel both leave without doing anything.
    await open.click();
    const dialog = page.getByRole('alertdialog', {
        name: 'Move this piece to the trash?',
    });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(open).toBeFocused();

    await open.click();
    await dialog.getByRole('button', { name: 'Move to trash' }).click();
    await expect(dialog).toBeHidden();

    const message = page
        .locator('[data-sonner-toast]')
        .filter({ hasText: 'The sample piece was moved to the trash.' });
    await expect(message).toBeVisible();

    // Undo is reachable from the keyboard: Alt+T moves into the messages,
    // then Tab goes through the message (Sonner makes it focusable) to Undo.
    const undo = message.getByRole('button', { name: 'Undo' });
    await page.keyboard.press('Alt+t');
    await expect(page.locator('[data-sonner-toaster]')).toBeFocused();
    for (
        let tabs = 0;
        tabs < 3 && !(await undo.evaluate((b) => b === document.activeElement));
        tabs++
    ) {
        await page.keyboard.press('Tab');
    }
    await expect(undo).toBeFocused();
    await page.keyboard.press('Enter');

    await expect(message).toBeHidden();
    await expect(page.locator('[data-test="last-action"]')).toHaveText(
        'Last choice: Undo was chosen.',
    );
});

test('an undo message stays long enough to read, and waits while pointed at', async ({
    page,
}) => {
    await page.clock.install();
    await page.goto('/studio/reference');

    const show = page.getByRole('button', { name: 'Show an undo message' });
    const message = page
        .locator('[data-sonner-toast]')
        .filter({ hasText: 'The sample piece was moved to the trash.' });

    // Left alone, it is still there after ten seconds and gone after fifteen.
    await show.click();
    await expect(message).toBeVisible();
    await page.clock.runFor(10_500);
    await expect(message).toBeVisible();
    await page.clock.runFor(5_000);
    await expect(message).toBeHidden();

    // While the pointer rests on it, it waits; it carries on once the
    // pointer leaves.
    await show.click();
    await expect(message).toBeVisible();
    await message.hover();
    await page.clock.runFor(30_000);
    await expect(message).toBeVisible();
    await page.mouse.move(0, 0);
    await page.clock.runFor(16_000);
    await expect(message).toBeHidden();
});
