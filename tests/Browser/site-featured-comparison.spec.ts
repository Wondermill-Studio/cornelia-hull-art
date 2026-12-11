import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { watchForProblems } from './support';

/**
 * The featured-panel comparison (the design audit's AU-42, `D-240`): an
 * experiment for the owner's eye, not a page of the site. That it draws
 * both arrangements, that B differs from A only below the desktop layout,
 * and no more: the featured pieces' own behaviour is tested where they
 * are used (site-home.spec.ts, public-home.spec.ts).
 */

const comparison = '/styleguide/featured-comparison?set=panorama&show=both';

const panel = (page: Page, variant: 'a' | 'b'): Locator =>
    page.locator(`[data-variant="${variant}"] [data-slot="featured-pieces"]`);

/** Where a part of the panel is, measured from the panel's own corner. */
async function placeOf(panel: Locator, slot: string, shown = false) {
    const [outer, inner] = await Promise.all([
        panel.boundingBox(),
        panel
            .locator(`[data-slot="${slot}"]${shown ? '[data-shown]' : ''}`)
            .first()
            .boundingBox(),
    ]);

    if (!outer || !inner) {
        throw new Error(`No ${slot} to measure.`);
    }

    return {
        left: Math.round(inner.x - outer.x),
        top: Math.round(inner.y - outer.y),
        width: Math.round(inner.width),
        height: Math.round(inner.height),
    };
}

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('both arrangements are drawn, and B has the picker above the picture', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto(comparison);

        for (const variant of ['a', 'b'] as const) {
            await expect(panel(page, variant)).toBeVisible();
            await expect(
                panel(page, variant).getByRole('button', { name: /of 4$/ }),
            ).toHaveCount(4);
        }

        const today = panel(page, 'a');
        const proposed = panel(page, 'b');

        expect((await placeOf(today, 'featured-picker')).top).toBeGreaterThan(
            (await placeOf(today, 'featured-stage')).top,
        );
        expect((await placeOf(proposed, 'featured-picker')).top).toBeLessThan(
            (await placeOf(proposed, 'featured-stage')).top,
        );

        // Choosing the very wide piece: A keeps its size, B follows it and
        // its picker stays where it is.
        const before = {
            a: await today.boundingBox(),
            b: await proposed.boundingBox(),
            picker: await placeOf(proposed, 'featured-picker'),
        };

        await today.getByRole('button', { name: /2 of 4$/ }).click();
        await proposed.getByRole('button', { name: /2 of 4$/ }).click();
        await expect(proposed.getByRole('heading', { level: 2 })).toHaveText(
            'Panorama',
        );
        await expect
            .poll(async () => (await proposed.boundingBox())?.height)
            .toBeLessThan((before.b?.height ?? 0) - 100);

        expect((await today.boundingBox())?.height).toBe(before.a?.height);
        expect(await placeOf(proposed, 'featured-picker')).toEqual(
            before.picker,
        );
        expect(problems).toEqual([]);
    });
});

test.describe('on a desktop', () => {
    test.use({ viewport: { width: 1366, height: 768 } });

    test('the two arrangements are the same', async ({ page }) => {
        await page.goto(comparison);

        for (const choose of [null, /2 of 4$/, /3 of 4$/]) {
            if (choose) {
                for (const variant of ['a', 'b'] as const) {
                    await panel(page, variant)
                        .getByRole('button', { name: choose })
                        .click();
                }
                await expect(
                    panel(page, 'b').getByRole('heading', { level: 2 }),
                ).toHaveText(
                    await panel(page, 'a')
                        .getByRole('heading', { level: 2 })
                        .innerText(),
                );
            }

            // Once both have come to rest: the words arrive with a small
            // rise, and the second panel was pressed after the first.
            await expect(async () => {
                for (const slot of ['featured-picker', 'featured-stage']) {
                    expect(await placeOf(panel(page, 'b'), slot), slot).toEqual(
                        await placeOf(panel(page, 'a'), slot),
                    );
                }

                expect(
                    await placeOf(panel(page, 'b'), 'featured-words', true),
                ).toEqual(
                    await placeOf(panel(page, 'a'), 'featured-words', true),
                );
            }).toPass({ timeout: 5_000 });
        }
    });
});
