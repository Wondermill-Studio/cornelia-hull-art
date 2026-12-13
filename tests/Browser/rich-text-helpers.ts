import { expect } from '@playwright/test';
import type { Locator, Page, TestInfo } from '@playwright/test';
import { settle, themed, watchForProblems } from './support';
import type { ThemeSlug } from './support';

/**
 * Helpers for the rich text editor demo at the bottom of /styleguide
 * (resources/js/components/rich-text/rich-text-demo.tsx).
 */

export type DemoEditor =
    | 'Default editor'
    | 'Minimal editor'
    | 'With a character limit'
    | 'Disabled editor';

/** Behaviour tests run once, on the desktop project. */
export function desktopOnly(testInfo: TestInfo): boolean {
    return testInfo.project.name !== 'desktop';
}

/** Opens the styleguide and waits until the lazily loaded editors are in. */
export async function openDemo(
    page: Page,
    theme: ThemeSlug = 'morning-mist',
): Promise<string[]> {
    const problems = watchForProblems(page);

    await page.goto(themed('/styleguide', theme));
    await settle(page);
    await expect(page.getByRole('toolbar')).toHaveCount(4);

    return problems;
}

export function demoEditor(page: Page, label: DemoEditor) {
    const textbox = page.getByRole('textbox', { name: label, exact: true });
    const root = page
        .locator('[data-slot="rich-text-editor"]')
        .filter({ has: textbox });
    const toolbar = root.getByRole('toolbar', { name: 'Text formatting' });

    return {
        root,
        textbox,
        toolbar,
        button: (name: string) =>
            toolbar.getByRole('button', { name, exact: true }),
        /** The hidden form input: what the editor reports through onChange. */
        saved: root.locator('input[type="hidden"]'),
    };
}

/** Replaces the editor's content by selecting everything and typing. */
export async function replaceText(
    page: Page,
    textbox: Locator,
    text: string,
): Promise<void> {
    await textbox.click();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.type(text);
}

/** Pastes HTML (and its plain text) into an editor, as the clipboard would. */
export async function pasteHtml(target: Locator, html: string): Promise<void> {
    await target.evaluate((element, content) => {
        const data = new DataTransfer();

        data.setData('text/html', content);
        data.setData('text/plain', content.replace(/<[^>]+>/g, ''));
        element.dispatchEvent(
            new ClipboardEvent('paste', {
                clipboardData: data,
                bubbles: true,
                cancelable: true,
            }),
        );
    }, html);
}

/** Pastes plain text, as the clipboard would. */
export async function pasteText(target: Locator, text: string): Promise<void> {
    await target.evaluate((element, content) => {
        const data = new DataTransfer();

        data.setData('text/plain', content);
        element.dispatchEvent(
            new ClipboardEvent('paste', {
                clipboardData: data,
                bubbles: true,
                cancelable: true,
            }),
        );
    }, text);
}

/** Describes the focused element, for assertions about focus. */
export function focused(page: Page) {
    return page.evaluate(() => {
        const element = document.activeElement;

        return {
            role: element?.getAttribute('role') ?? element?.tagName ?? '',
            label: element?.getAttribute('aria-label') ?? '',
            id: element?.id ?? '',
        };
    });
}

/** A 1×1 PNG. */
export const tinyPng = {
    name: 'dot.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==',
        'base64',
    ),
};
