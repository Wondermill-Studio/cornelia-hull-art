import { expect, test } from '@playwright/test';
import type { Locator } from '@playwright/test';
import {
    demoEditor,
    desktopOnly,
    openDemo,
    pasteHtml,
} from './rich-text-helpers';
import { themes } from './support';

/** Box of an element, rounded to whole pixels. */
async function box(locator: Locator) {
    const bounds = await locator.boundingBox();

    expect(bounds).not.toBeNull();

    return {
        top: Math.round(bounds!.y),
        bottom: Math.round(bounds!.y + bounds!.height),
        left: Math.round(bounds!.x),
        right: Math.round(bounds!.x + bounds!.width),
        width: Math.round(bounds!.width),
        height: Math.round(bounds!.height),
    };
}

test.describe('rich text layout', () => {
    test('the toolbar wraps above the text with large targets', async ({
        page,
    }) => {
        const problems = await openDemo(page);

        for (const label of [
            'Default editor',
            'Minimal editor',
            'With a character limit',
            'Disabled editor',
        ] as const) {
            const editor = demoEditor(page, label);
            const toolbar = await box(editor.toolbar);
            const text = await box(editor.textbox);
            const outer = await box(editor.root);

            expect(
                toolbar.bottom,
                `${label}: toolbar above text`,
            ).toBeLessThanOrEqual(text.top);

            for (const button of await editor.toolbar
                .getByRole('button')
                .all()) {
                const target = await box(button);
                const name = await button.getAttribute('aria-label');

                expect(target.height, `${name} height`).toBeGreaterThanOrEqual(
                    40,
                );
                expect(target.width, `${name} width`).toBeGreaterThanOrEqual(
                    40,
                );
                expect(target.right, `${name} inside`).toBeLessThanOrEqual(
                    outer.right,
                );
                expect(target.bottom, `${name} above text`).toBeLessThanOrEqual(
                    text.top,
                );
            }
        }

        expect(problems).toEqual([]);
    });

    test('pictures are never cropped and never overflow', async ({ page }) => {
        const problems = await openDemo(page);
        const editor = demoEditor(page, 'Default editor');

        await editor.textbox.locator('p').first().click();
        await pasteHtml(
            editor.textbox,
            '<img src="/placeholders/painting-landscape.svg" alt="Wide"><img src="/placeholders/painting-portrait.svg" alt="Tall">',
        );

        for (const area of [
            editor.textbox,
            page.getByTestId('rich-text-preview'),
        ]) {
            for (const name of ['Wide', 'Tall']) {
                const image = area.getByRole('img', { name });

                await expect(image).toBeVisible();
                await expect
                    .poll(() =>
                        image.evaluate((img: HTMLImageElement) => img.complete),
                    )
                    .toBe(true);
                const fit = await image.evaluate((img: HTMLImageElement) => {
                    const style = getComputedStyle(img);
                    const container =
                        img.parentElement!.getBoundingClientRect();
                    const rect = img.getBoundingClientRect();

                    return {
                        objectFit: style.objectFit,
                        fits: rect.right <= container.right + 0.5,
                        ratio: rect.width / rect.height,
                        natural: img.naturalWidth / img.naturalHeight,
                    };
                });

                expect(fit.objectFit).toBe('fill');
                expect(fit.fits, `${name} fits its container`).toBe(true);
                expect(fit.ratio).toBeCloseTo(fit.natural, 1);
            }
        }

        expect(problems).toEqual([]);
    });
});

/** The editor and RichTextContent show the same text the same way. */
for (const theme of themes) {
    test(`editor and published text match in ${theme}`, async ({
        page,
    }, testInfo) => {
        test.skip(desktopOnly(testInfo), 'one viewport is enough');
        const problems = await openDemo(page, theme);
        const editor = demoEditor(page, 'Default editor');
        const preview = page.getByTestId('rich-text-preview');

        const styleOf = (locator: Locator) =>
            locator.evaluate((element) => {
                const style = getComputedStyle(element);

                return {
                    fontFamily: style.fontFamily,
                    fontSize: style.fontSize,
                    fontWeight: style.fontWeight,
                    fontStyle: style.fontStyle,
                    lineHeight: style.lineHeight,
                    color: style.color,
                    marginBottom: style.marginBottom,
                    listStyleType: style.listStyleType,
                    borderLeft: style.borderLeftColor,
                };
            });

        for (const selector of [
            'h2',
            'p',
            'strong',
            'em',
            'ul',
            'li',
            'blockquote',
            'blockquote p',
        ]) {
            expect(
                await styleOf(editor.textbox.locator(selector).first()),
                selector,
            ).toEqual(await styleOf(preview.locator(selector).first()));
        }

        // Headings use the theme's heading font and weight.
        const heading = await editor.textbox
            .locator('h2')
            .evaluate((element) => ({
                family: getComputedStyle(element).fontFamily,
                weight: getComputedStyle(element).fontWeight,
                themeFamily: getComputedStyle(element)
                    .getPropertyValue('--heading-font')
                    .trim(),
                themeWeight: getComputedStyle(element)
                    .getPropertyValue('--heading-weight')
                    .trim(),
            }));
        const unquoted = (family: string) => family.replace(/["']/g, '');

        expect(unquoted(heading.family)).toBe(unquoted(heading.themeFamily));
        expect(heading.weight).toBe(heading.themeWeight);

        expect(problems).toEqual([]);
    });
}
