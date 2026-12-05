import { expect, test } from '@playwright/test';
import {
    demoEditor,
    desktopOnly,
    openDemo,
    pasteHtml,
    pasteText,
    replaceText,
} from './rich-text-helpers';

const toolbarLabels = [
    'Heading',
    'Subheading',
    'Bold',
    'Italic',
    'Bullets',
    'Numbers',
    'Quote',
    'Link',
    'Picture',
    'Undo',
    'Redo',
];

/**
 * The minimal, character-limited and disabled editors, the controlled value
 * and what a form around the editors submits.
 */
test.describe('rich text variants', () => {
    test.beforeEach(() => {
        test.skip(desktopOnly(test.info()), 'behaviour, not layout');
    });

    test('each editor offers only its own controls', async ({ page }) => {
        const problems = await openDemo(page);

        const expectButtons = async (
            label: Parameters<typeof demoEditor>[1],
            names: string[],
        ) => {
            const buttons = demoEditor(page, label).toolbar.getByRole('button');

            // Visible labels, and the same accessible names.
            await expect(buttons).toHaveText(names);
            for (const [index, name] of names.entries()) {
                await expect(buttons.nth(index)).toHaveAccessibleName(name);
            }
        };

        await expectButtons('Default editor', toolbarLabels);
        await expectButtons('Minimal editor', ['Bold', 'Italic', 'Link']);
        await expectButtons('With a character limit', [
            'Bold',
            'Italic',
            'Link',
        ]);

        expect(problems).toEqual([]);
    });

    test('the minimal editor keeps the text of markup it does not offer', async ({
        page,
    }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Minimal editor');

        await editor.textbox.click();
        await page.keyboard.press('ControlOrMeta+a');
        await pasteHtml(
            editor.textbox,
            '<h2>Title</h2><ul><li>One</li></ul><blockquote>Said</blockquote>' +
                '<p><strong>b</strong> <em>i</em> <a href="https://example.com">ok</a> <a href="javascript:alert(1)">bad</a></p>' +
                '<img src="https://example.com/a.jpg" alt="dropped">',
        );
        await expect(editor.saved).toHaveValue(
            '<p>Title</p><p>One</p><p>Said</p><p><strong>b</strong> <em>i</em> <a rel="noopener noreferrer" href="https://example.com">ok</a> bad</p>',
        );

        await editor.textbox.getByText('Title').dblclick();
        await editor.button('Bold').click();
        await expect(editor.saved).toHaveValue(
            /^<p><strong>Title<\/strong><\/p>/,
        );
        // No Undo button in the minimal set, but the shortcut still works.
        await page.keyboard.press('ControlOrMeta+z');
        await expect(editor.saved).toHaveValue(/^<p>Title<\/p>/);

        expect(problems).toEqual([]);
    });

    test('the character limit stops typing and pasting', async ({ page }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'With a character limit');
        const counter = editor.root.getByText(/of 80 characters/);

        await expect(editor.textbox).toHaveAttribute('aria-invalid', 'true');
        await expect(counter).toHaveText('0 of 80 characters');
        await expect(editor.textbox).toHaveAttribute(
            'aria-describedby',
            (await counter.getAttribute('id')) ?? 'missing',
        );

        await editor.textbox.click();
        await page.keyboard.type('x'.repeat(85));
        await expect(counter).toHaveText('80 of 80 characters (limit reached)');
        await expect(editor.textbox).toHaveText('x'.repeat(80));
        await expect(editor.textbox).toHaveAttribute('aria-invalid', 'false');

        await page.keyboard.press('ControlOrMeta+a');
        await page.keyboard.type('Hello ');
        await pasteText(editor.textbox, 'y'.repeat(100));
        await expect(counter).toHaveText('80 of 80 characters (limit reached)');
        await expect(editor.textbox).toHaveText(`Hello ${'y'.repeat(74)}`);

        await page.keyboard.press('ControlOrMeta+a');
        await page.keyboard.press('Delete');
        await expect(counter).toHaveText('0 of 80 characters');
        await expect(editor.textbox).toHaveAttribute('aria-invalid', 'true');

        expect(problems).toEqual([]);
    });

    test('the disabled editor cannot be changed, focused or submitted', async ({
        page,
    }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Disabled editor');

        await expect(editor.textbox).toHaveAttribute(
            'contenteditable',
            'false',
        );
        await expect(editor.textbox).toHaveAttribute('aria-disabled', 'true');
        await expect(editor.textbox).not.toHaveAttribute('tabindex');
        for (const button of await editor.toolbar.getByRole('button').all()) {
            await expect(button).toBeDisabled();
        }

        await editor.textbox.click({ force: true });
        await page.keyboard.type('changed');
        await expect(editor.textbox).toHaveText('This text cannot be edited.');
        await page.keyboard.press('ControlOrMeta+k');
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(editor.saved).toBeDisabled();

        expect(problems).toEqual([]);
    });

    test('value, onChange and the form stay in step', async ({ page }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Default editor');
        const preview = page.getByTestId('rich-text-preview');

        // Clearing from outside empties the editor and reports ''.
        await page.getByRole('button', { name: 'Clear' }).click();
        await expect(editor.saved).toHaveValue('');
        await expect(editor.textbox).toHaveText('');
        await expect(preview).toHaveCount(0);

        // Empty lines alone still count as empty.
        await editor.textbox.click();
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await expect(editor.saved).toHaveValue('');

        await page.keyboard.type('Typed text');
        await expect(editor.saved).toHaveValue(
            '<p></p><p></p><p>Typed text</p>',
        );
        await expect(preview).toContainText('Typed text');

        // A heading at the end does not save Tiptap's trailing empty line.
        await replaceText(page, editor.textbox, 'Last heading');
        await editor.button('Heading').click();
        await expect(editor.saved).toHaveValue('<h2>Last heading</h2>');

        await page
            .getByRole('button', { name: 'Restore the sample text' })
            .click();
        await expect(editor.textbox.getByRole('heading')).toHaveText(
            'Morning on the lake',
        );
        await expect(preview.getByRole('heading')).toHaveText(
            'Morning on the lake',
        );

        // The disabled editor is not sent.
        await page.getByRole('button', { name: 'Send the form' }).click();
        const sent = JSON.parse(
            await page
                .getByRole('status', { name: 'What the form sent' })
                .innerText(),
        ) as Record<string, string>;
        expect(Object.keys(sent)).toEqual(['description', 'caption']);
        expect(sent.description).toMatch(/^<h2>Morning on the lake<\/h2>/);

        expect(problems).toEqual([]);
    });
});
