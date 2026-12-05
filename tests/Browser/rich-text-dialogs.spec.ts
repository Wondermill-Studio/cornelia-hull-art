import { expect, test } from '@playwright/test';
import {
    demoEditor,
    desktopOnly,
    focused,
    openDemo,
    pasteHtml,
    pasteText,
    replaceText,
    tinyPng,
} from './rich-text-helpers';

/**
 * The link and picture dialogs: validation, the markup they insert, keyboard
 * use, and that they never submit the form around the editor.
 */
test.describe('rich text dialogs', () => {
    test.beforeEach(() => {
        test.skip(desktopOnly(test.info()), 'behaviour, not layout');
    });

    test('links: add, validate, normalise, change, remove', async ({
        page,
    }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Default editor');
        const dialog = page.getByRole('dialog');
        const address = dialog.getByLabel('Web address or email');

        await replaceText(page, editor.textbox, 'Visit my site today');
        // Select "site" with the keyboard, then open with the shortcut.
        await editor.textbox.getByText('Visit my site today').click();
        await page.keyboard.press('Home');
        for (let step = 0; step < 9; step++) {
            await page.keyboard.press('ArrowRight');
        }
        await page.keyboard.press('Shift+ArrowRight');
        await page.keyboard.press('Shift+ArrowRight');
        await page.keyboard.press('Shift+ArrowRight');
        await page.keyboard.press('Shift+ArrowRight');
        await page.keyboard.press('ControlOrMeta+k');

        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('heading', { name: 'Add a link' }),
        ).toBeVisible();
        await expect(address).toBeFocused();
        // A selection needs no "Words to show".
        await expect(dialog.getByLabel('Words to show')).toHaveCount(0);

        for (const bad of [
            'javascript:alert(1)',
            'not a web address',
            'ftp://example.com',
            'localhost',
            '//evil.example',
        ]) {
            await address.fill(bad);
            await page.keyboard.press('Enter');
            await expect(dialog.getByRole('alert')).toHaveText(
                'Enter a web address such as https://example.com, or an email address.',
            );
            await expect(address).toHaveAttribute('aria-invalid', 'true');
            await expect(address).toBeFocused();
        }

        await address.fill('  example.com/page  ');
        await page.keyboard.press('Enter');
        await expect(dialog).toBeHidden();
        await expect(editor.saved).toHaveValue(
            '<p>Visit my <a rel="noopener noreferrer" href="https://example.com/page">site</a> today</p>',
        );
        await expect
            .poll(async () => (await focused(page)).role)
            .toBe('textbox');
        await expect(editor.button('Link')).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        // With the cursor in the link: change it and open in a new tab.
        await editor.textbox.getByRole('link', { name: 'site' }).click();
        await editor.button('Link').click();
        await expect(
            dialog.getByRole('heading', { name: 'Change link' }),
        ).toBeVisible();
        await expect(address).toHaveValue('https://example.com/page');
        await address.fill('www.example.org');
        await dialog.getByLabel('Open in a new tab').check();
        await dialog.getByRole('button', { name: 'Save link' }).click();
        await expect(editor.saved).toHaveValue(
            '<p>Visit my <a target="_blank" rel="noopener noreferrer" href="https://www.example.org">site</a> today</p>',
        );

        // Escape closes without changes and gives focus back to the text.
        await page.keyboard.press('ControlOrMeta+k');
        await expect(dialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect
            .poll(async () => (await focused(page)).role)
            .toBe('textbox');
        await expect(editor.saved).toHaveValue(/www\.example\.org/);

        await page.keyboard.press('ControlOrMeta+k');
        await dialog.getByRole('button', { name: 'Remove link' }).click();
        await expect(editor.saved).toHaveValue('<p>Visit my site today</p>');

        // Nothing selected: ask for the words too, and accept an email.
        await page.keyboard.press('End');
        await page.keyboard.type(' or ');
        await page.keyboard.press('ControlOrMeta+k');
        await expect(dialog.getByLabel('Words to show')).toBeFocused();
        await address.fill('me@example.com');
        await dialog.getByRole('button', { name: 'Save link' }).click();
        await expect(dialog.getByRole('alert')).toHaveText(
            'Enter the words people should click.',
        );
        await expect(dialog.getByLabel('Words to show')).toBeFocused();
        await dialog.getByLabel('Words to show').fill('write to me');
        await dialog.getByRole('button', { name: 'Save link' }).click();
        await page.keyboard.type('.');
        await expect(editor.saved).toHaveValue(
            '<p>Visit my site today or <a rel="noopener noreferrer" href="mailto:me@example.com">write to me</a>.</p>',
        );

        // Typing an address does not link it; pasting one does.
        await page.keyboard.type(' See example.net ');
        await pasteText(editor.textbox, 'https://example.org');
        await expect(editor.saved).toHaveValue(
            /\. See example\.net <a rel="noopener noreferrer" href="https:\/\/example\.org">https:\/\/example\.org<\/a><\/p>$/,
        );

        // The dialog's Enter did not submit the form around the editor.
        await expect(
            page.getByRole('status', { name: 'What the form sent' }),
        ).toHaveCount(0);

        expect(problems).toEqual([]);
    });

    test('pictures: a description or "only decoration" is required', async ({
        page,
    }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Default editor');
        const dialog = page.getByRole('dialog');

        await replaceText(page, editor.textbox, 'Before the picture');
        await editor.button('Picture').click();
        await expect(
            dialog.getByRole('heading', { name: 'Add a picture' }),
        ).toBeVisible();

        await dialog.getByRole('button', { name: 'Add picture' }).click();
        await expect(dialog.getByRole('alert')).toHaveText([
            'Choose a picture from your computer.',
            'Describe the picture, or tick the box below.',
        ]);
        await expect(
            dialog.getByLabel('Picture', { exact: true }),
        ).toBeFocused();

        await dialog.getByLabel('Picture', { exact: true }).setInputFiles({
            name: 'notes.txt',
            mimeType: 'text/plain',
            buffer: Buffer.from('hello'),
        });
        await expect(dialog.getByRole('alert').first()).toHaveText(
            'That file is not a JPEG, PNG, WebP or GIF picture.',
        );

        await dialog
            .getByLabel('Picture', { exact: true })
            .setInputFiles(tinyPng);
        await dialog.getByRole('button', { name: 'Add picture' }).click();
        await expect(dialog.getByRole('alert')).toHaveText(
            'Describe the picture, or tick the box below.',
        );
        await expect(dialog.getByLabel('Describe the picture')).toBeFocused();

        await dialog.getByLabel('Describe the picture').fill('A tiny dot');
        await dialog.getByRole('button', { name: 'Add picture' }).click();
        await expect(dialog).toBeHidden();
        await expect
            .poll(async () => (await focused(page)).role)
            .toBe('textbox');
        await expect(editor.saved).toHaveValue(
            /^<p>Before the picture<\/p><img src="blob:[^"]+" alt="A tiny dot">$/,
        );
        await expect(
            editor.textbox.getByRole('img', { name: 'A tiny dot' }),
        ).toBeVisible();

        // A decorative picture gets an empty description.
        await editor.button('Picture').click();
        await dialog
            .getByLabel('Picture', { exact: true })
            .setInputFiles(tinyPng);
        await dialog.getByLabel('This picture is only decoration').check();
        await expect(dialog.getByLabel('Describe the picture')).toBeDisabled();
        await dialog.getByRole('button', { name: 'Add picture' }).click();
        await expect(dialog).toBeHidden();
        await expect(editor.saved).toHaveValue(
            /<img src="blob:[^"]+" alt="">$/,
        );

        expect(problems).toEqual([]);
    });

    test('pasted pictures are kept only from addresses the server keeps', async ({
        page,
    }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Default editor');

        await replaceText(page, editor.textbox, 'Text');
        await pasteHtml(
            editor.textbox,
            '<img src="data:image/png;base64,iVBORw0KGgo=" alt="embedded">' +
                '<img src="http://insecure.example/a.jpg" alt="insecure">' +
                '<img src="//other.example/a.jpg" alt="scheme-relative">' +
                '<img src="/placeholders/egg.svg" alt="stored">',
        );
        await expect(editor.saved).toHaveValue(
            /<img src="\/placeholders\/egg\.svg" alt="stored">/,
        );
        await expect(editor.saved).not.toHaveValue(
            /data:|insecure|other\.example/,
        );

        // A picture file pasted from the clipboard is ignored.
        await editor.textbox.evaluate((element) => {
            const data = new DataTransfer();

            data.items.add(
                new File([new Uint8Array([137, 80, 78, 71])], 'x.png', {
                    type: 'image/png',
                }),
            );
            element.dispatchEvent(
                new ClipboardEvent('paste', {
                    clipboardData: data,
                    bubbles: true,
                    cancelable: true,
                }),
            );
        });
        await expect(editor.textbox.getByRole('img')).toHaveCount(1);

        expect(problems).toEqual([]);
    });
});
