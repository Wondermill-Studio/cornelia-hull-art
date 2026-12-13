import { expect, test } from '@playwright/test';
import { settle, themed, themes, watchForProblems } from './support';

/**
 * The /styleguide reference page: contents, theme switcher and the live
 * token readouts. Layout is covered by smoke.spec.ts on every viewport.
 */
for (const theme of themes) {
    test(`styleguide navigation and readouts in ${theme}`, async ({
        page,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
        const problems = watchForProblems(page);

        await page.goto(themed('/styleguide', theme));
        await settle(page);

        // The theme switcher marks the current theme, named in the h1.
        const switcher = page.getByRole('navigation', { name: 'Themes' });
        const current = switcher.locator('[aria-current="page"]');

        await expect(switcher.getByRole('link')).toHaveCount(themes.length);
        await expect(current).toHaveCount(1);
        await expect(current).toHaveAttribute(
            'href',
            new RegExp(`theme=${theme}$`),
        );
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            await current.innerText(),
        );
        // The typefaces are named here, where the studio's description of
        // a look leaves them out.
        await expect(
            page.locator('header p').filter({ hasText: 'Set in ' }),
        ).toHaveText(
            / Set in [A-Z][\w ]+ and [A-Z][\w ]+\. A (light|dark) theme\.$/,
        );

        // Every contents link leads to a section headed with its own text.
        const contents = page.getByRole('navigation', { name: 'Sections' });
        const links = await contents.getByRole('link').all();

        expect(links.length).toBeGreaterThan(5);
        for (const link of links) {
            const href = await link.getAttribute('href');
            const section = page.locator(href!);

            await expect(section).toHaveCount(1);
            await expect(
                section.getByRole('heading', { level: 2 }).first(),
            ).toHaveText(await link.innerText());
        }

        await contents.getByRole('link', { name: 'Rich text editor' }).click();
        await expect(page).toHaveURL(/#rich-text$/);
        await expect(page.locator('#rich-text')).toBeInViewport();

        // Every colour token resolves to a value in this theme.
        const readouts = page.locator('#colours li code');

        expect(await readouts.count()).toBeGreaterThan(20);
        for (const value of await readouts.allInnerTexts()) {
            expect(value.trim()).not.toBe('');
        }

        // The wide button table scrolls, and keyboards can reach it.
        const table = page.getByRole('region', {
            name: 'Button variants and sizes',
        });

        await expect(table).toHaveAttribute('tabindex', '0');

        expect(problems).toEqual([]);
    });
}
