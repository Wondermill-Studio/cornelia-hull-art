import { expect, test } from '@playwright/test';
import { themes } from './support';
import {
    demoEditor,
    desktopOnly,
    focused,
    openDemo,
    replaceText,
} from './rich-text-helpers';

/**
 * The default editor's toolbar and shortcuts produce the expected markup,
 * and the toolbar reports the formatting under the cursor.
 */
test.describe('rich text formatting', () => {
    test.beforeEach(() => {
        test.skip(desktopOnly(test.info()), 'behaviour, not layout');
    });

    test('toolbar buttons produce headings, marks, lists and quotes', async ({
        page,
    }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Default editor');

        await replaceText(page, editor.textbox, 'Hello world');
        await expect(editor.saved).toHaveValue('<p>Hello world</p>');

        await editor.button('Heading').click();
        await expect(editor.saved).toHaveValue('<h2>Hello world</h2>');
        await expect(editor.button('Heading')).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        // Lists cannot hold a heading, so the buttons say so.
        await expect(editor.button('Bullets')).toBeDisabled();

        await editor.button('Subheading').click();
        await expect(editor.saved).toHaveValue('<h3>Hello world</h3>');
        await editor.button('Subheading').click();
        await expect(editor.saved).toHaveValue('<p>Hello world</p>');
        await expect(editor.button('Subheading')).toHaveAttribute(
            'aria-pressed',
            'false',
        );

        await editor.textbox.getByText('Hello world').dblclick();
        await editor.button('Bold').click();
        await expect(editor.button('Bold')).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await editor.button('Italic').click();
        await expect(editor.saved).toHaveValue(
            '<p>Hello <strong><em>world</em></strong></p>',
        );

        await page.keyboard.press('End');
        await page.keyboard.press('Enter');
        await editor.button('Italic').click();
        await editor.button('Bold').click();
        await page.keyboard.type('One');
        await editor.button('Bullets').click();
        await expect(editor.button('Bullets')).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await expect(editor.button('Heading')).toBeDisabled();
        await expect(editor.button('Quote')).toBeDisabled();
        await page.keyboard.press('Enter');
        await page.keyboard.type('Two');
        await page.keyboard.press('Tab');
        await expect(editor.saved).toHaveValue(
            '<p>Hello <strong><em>world</em></strong></p><ul><li><p>One</p><ul><li><p>Two</p></li></ul></li></ul>',
        );

        await editor.button('Numbers').click();
        await expect(editor.saved).toHaveValue(
            '<p>Hello <strong><em>world</em></strong></p><ul><li><p>One</p><ol><li><p>Two</p></li></ol></li></ul>',
        );

        // Two Enters leave the list; then a quote.
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await page.keyboard.type('Quoted');
        await editor.button('Quote').click();
        await expect(editor.button('Quote')).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await expect(editor.saved).toHaveValue(
            /<\/ul><blockquote><p>Quoted<\/p><\/blockquote>$/,
        );
        // Focus stays in the writing area after a toolbar click.
        await expect
            .poll(async () => (await focused(page)).role)
            .toBe('textbox');

        expect(problems).toEqual([]);
    });

    test('keyboard shortcuts toggle bold and italic, undo and redo', async ({
        page,
    }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Default editor');

        await expect(editor.button('Redo')).toBeDisabled();
        await replaceText(page, editor.textbox, 'Plain ');
        await page.keyboard.press('ControlOrMeta+b');
        await page.keyboard.type('bold');
        await page.keyboard.press('ControlOrMeta+b');
        await page.keyboard.press('ControlOrMeta+i');
        await page.keyboard.type(' italic');
        await expect(editor.saved).toHaveValue(
            '<p>Plain <strong>bold</strong><em> italic</em></p>',
        );

        await expect(editor.button('Undo')).toBeEnabled();
        await editor.button('Undo').click();
        await expect(editor.saved).not.toHaveValue(/italic/);
        await expect(editor.button('Redo')).toBeEnabled();
        await editor.button('Redo').click();
        await expect(editor.saved).toHaveValue(/italic/);

        await page.keyboard.press('ControlOrMeta+z');
        await expect(editor.saved).not.toHaveValue(/italic/);
        await page.keyboard.press('ControlOrMeta+Shift+z');
        await expect(editor.saved).toHaveValue(/italic/);

        // Typing in the middle keeps the cursor where it is.
        await replaceText(page, editor.textbox, 'The quick fox');
        await page.keyboard.press('Home');
        for (let step = 0; step < 4; step++) {
            await page.keyboard.press('ArrowRight');
        }
        await page.keyboard.type('very ');
        await expect(editor.saved).toHaveValue('<p>The very quick fox</p>');

        expect(problems).toEqual([]);
    });

    test('the toolbar is one Tab stop with arrow-key navigation', async ({
        page,
    }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Default editor');

        await editor.textbox.locator('p').first().click();
        await page.keyboard.press('Shift+Tab');
        await expect
            .poll(async () => (await focused(page)).label)
            .toBe('Heading');
        // The tooltip names the button and its shortcut.
        await page.keyboard.press('ArrowRight');
        await page.keyboard.press('ArrowRight');
        await expect.poll(async () => (await focused(page)).label).toBe('Bold');
        await expect(
            page.getByRole('tooltip', { name: /^Bold \((Ctrl\+B|⌘B)\)$/ }),
        ).toBeVisible();

        // Nothing to undo yet: Undo and Redo are disabled and skipped.
        await page.keyboard.press('End');
        await expect
            .poll(async () => (await focused(page)).label)
            .toBe('Picture');
        await page.keyboard.press('Home');
        await expect
            .poll(async () => (await focused(page)).label)
            .toBe('Heading');
        await page.keyboard.press('ArrowLeft');
        await expect
            .poll(async () => (await focused(page)).label)
            .toBe('Picture');

        // Tab leaves the toolbar for the text; Shift+Tab comes back to the
        // button used last, and once more leaves the toolbar.
        await page.keyboard.press('Tab');
        await expect
            .poll(async () => (await focused(page)).role)
            .toBe('textbox');
        await page.keyboard.press('Shift+Tab');
        await expect
            .poll(async () => (await focused(page)).label)
            .toBe('Picture');
        await page.keyboard.press('Shift+Tab');
        expect((await focused(page)).label).not.toMatch(
            /^(Heading|Subheading|Bold|Italic|Bullets|Numbers|Quote|Link|Picture|Undo|Redo)$/,
        );

        // Space on a focused button applies it.
        await editor.textbox.getByText('Morning on the lake').click();
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Home');
        await page.keyboard.press('Space');
        await expect(editor.saved).toHaveValue(/^<p>Morning on the lake<\/p>/);

        expect(problems).toEqual([]);
    });

    for (const theme of themes) {
        test(`keyboard focus shows on a pressed button in ${theme}`, async ({
            page,
        }) => {
            await openDemo(page, theme);
            const editor = demoEditor(page, 'Default editor');

            // The cursor is in a heading, so Heading is pressed and filled.
            await editor.textbox.getByText('Morning on the lake').click();
            await page.keyboard.press('Shift+Tab');
            await expect(editor.button('Heading')).toBeFocused();

            // The ring must not touch the fill: where the ring colour is the
            // fill colour (Alpine dusk) it would otherwise disappear. A gap
            // in a different colour has to sit between them.
            const { fill, rings } = await editor
                .button('Heading')
                .evaluate((element) => {
                    const style = getComputedStyle(element);
                    const layers = [
                        ...style.boxShadow.matchAll(
                            /([a-z]+\([^)]*\)) 0px 0px 0px ([\d.]+)px/g,
                        ),
                    ]
                        .filter((layer) => Number(layer[2]) > 0)
                        .sort((a, b) => Number(a[2]) - Number(b[2]))
                        .map((layer) => layer[1]);

                    return { fill: style.backgroundColor, rings: layers };
                });

            expect(rings.length).toBeGreaterThanOrEqual(2);
            expect(rings[0]).not.toBe(fill);
            expect(rings[0]).not.toBe(rings[1]);
        });
    }
});
