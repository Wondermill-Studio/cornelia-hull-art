import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { drawnContrast, settle, watchForProblems } from './support';

/**
 * The look a visitor who has chosen none is given: the dark one where the
 * browser asks for dark pages, the default elsewhere, and nothing stored of
 * it; their own choice first in every case. And the theme's one palette:
 * never recoloured by a browser that darkens pages, never shown without its
 * colours. What is read is what is drawn, not what the page asked for.
 */

const shown = (page: Page) =>
    page.evaluate(() => ({
        page: document.documentElement.dataset.theme,
        content:
            document.querySelector<HTMLElement>('#app [data-theme]')?.dataset
                .theme,
        painting: document
            .querySelector<HTMLImageElement>('.scenery-stage--hero img')
            ?.src.split('/themes/')[1]
            ?.split('/')[0],
        declared: document.querySelector<HTMLMetaElement>(
            'meta[name="color-scheme"]',
        )?.content,
        chosen: /site_theme=([^;]*)/.exec(document.cookie)?.[1] ?? null,
        stored: localStorage.length + sessionStorage.length,
    }));

const look = (slug: string, chosen: string | null = null) => ({
    page: slug,
    content: slug,
    painting: slug,
    declared: slug === 'blue-hour' ? 'only dark' : 'only light',
    chosen,
    stored: 0,
});

async function choose(page: Page, name: string): Promise<void> {
    const footer = page.getByRole('contentinfo');
    await footer.getByRole('button', { name: /^Site theme: / }).click();

    const picker = footer.getByRole('group', { name: 'Site theme' });
    await expect(picker).toHaveAttribute('data-state', 'open');
    await picker.evaluate(async (pill) => {
        await new Promise((resolve) => requestAnimationFrame(resolve));
        await Promise.allSettled(
            pill.getAnimations().map((animation) => animation.finished),
        );
    });
    await picker.getByRole('button', { name }).click();
}

/** The headline and the button over the painting can be read. */
async function expectReadable(page: Page, ink: 'dark' | 'light') {
    // Large words: 3 to 1 is the least; the site's are well above it.
    const headline = await drawnContrast(
        page.getByRole('heading', { level: 1 }),
    );
    expect(headline[ink]).toBeGreaterThan(4.5);

    const enter = await drawnContrast(
        page.getByRole('link', { name: 'Enter the gallery' }),
    );
    expect(enter[ink]).toBeGreaterThan(4.5);
}

test('a light device is shown the default and a dark one the dark look, whole and unrecorded @gate', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.emulateMedia({ colorScheme: 'light' });
    await page.goto('/');
    await settle(page);
    expect(await shown(page)).toEqual(look('morning-mist'));
    await expectReadable(page, 'dark');

    // Not while the page is open: it would begin to follow (below).
    await page.goto('about:blank');
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.goto('/');
    await settle(page);
    expect(await shown(page)).toEqual(look('blue-hour'));
    await expectReadable(page, 'light');

    // It stays through the site and on a reload.
    await page.goto('/gallery');
    await settle(page);
    expect((await shown(page)).page).toBe('blue-hour');
    expect((await shown(page)).chosen).toBeNull();

    expect(problems).toEqual([]);
});

test('no look but the right one is ever drawn on a dark device', async ({
    page,
}) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.addInitScript(() => {
        const seen: string[] = [];
        (window as unknown as { __seen: string[] }).__seen = seen;

        const look = () => {
            if (document.body) {
                const colour = getComputedStyle(
                    document.documentElement,
                ).backgroundColor;

                if (seen.at(-1) !== colour) {
                    seen.push(colour);
                }
            }

            requestAnimationFrame(look);
        };
        requestAnimationFrame(look);
    });
    await page.goto('/');
    await settle(page);

    expect(
        await page.evaluate(
            () => (window as unknown as { __seen: string[] }).__seen,
        ),
    ).toEqual(['rgb(21, 29, 38)']);
});

test('while nothing is chosen the page follows the device; a choice ends that', async ({
    page,
}) => {
    await page.emulateMedia({ colorScheme: 'light' });
    await page.goto('/');
    await settle(page);

    await page.emulateMedia({ colorScheme: 'dark' });
    await expect.poll(() => shown(page)).toEqual(look('blue-hour'));
    await page.emulateMedia({ colorScheme: 'light' });
    await expect.poll(() => shown(page)).toEqual(look('morning-mist'));

    // The look already shown, pressed: it is a choice now.
    await choose(page, 'Morning Mist & Spruce');
    await expect
        .poll(() => shown(page))
        .toEqual(look('morning-mist', 'morning-mist'));
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.waitForTimeout(800);
    expect((await shown(page)).page).toBe('morning-mist');

    // And on every page after, whatever the device is set to.
    await page.reload();
    await settle(page);
    expect(await shown(page)).toEqual(look('morning-mist', 'morning-mist'));
});

test('a look chosen while the device’s is on its way is the one shown', async ({
    page,
}) => {
    await page.emulateMedia({ colorScheme: 'light' });
    await page.goto('/');
    await settle(page);

    let release: () => void = () => undefined;
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route('**/themes/blue-hour/manifest*', async (route) => {
        await held;
        await route.continue();
    });
    const asked = page.waitForRequest('**/themes/blue-hour/manifest*');
    await page.emulateMedia({ colorScheme: 'dark' });
    await asked;
    await choose(page, 'Rose Dawn Over the Peaks');
    await expect
        .poll(() => shown(page))
        .toEqual(look('rose-dawn', 'rose-dawn'));
    release();
    await page.waitForTimeout(1000);
    expect(await shown(page)).toEqual(look('rose-dawn', 'rose-dawn'));
});

test('a browser that darkens pages by itself leaves the words as they are', async ({
    page,
    browserName,
}) => {
    test.skip(browserName !== 'chromium', 'only Chromium can be told to');

    const session = await page.context().newCDPSession(page);
    const darken = (enabled: boolean) =>
        session.send(
            'Emulation.setAutoDarkModeOverride',
            enabled ? { enabled } : {},
        );
    const headline = page.getByRole('heading', { level: 1 });

    for (const [scheme, slug, ink] of [
        ['light', 'morning-mist', 'dark'],
        ['dark', 'blue-hour', 'light'],
    ] as const) {
        await page.emulateMedia({ colorScheme: scheme });
        await page.goto('/');
        await settle(page);
        expect((await shown(page)).page).toBe(slug);

        // Drawn as it is without: the same contrast to the eye.
        await darken(false);
        await page.waitForTimeout(200);
        const plain = await drawnContrast(headline);
        await darken(true);
        await page.waitForTimeout(200);
        const darkened = await drawnContrast(headline);
        expect(Math.abs(darkened[ink] - plain[ink])).toBeLessThan(0.3);
        await expectReadable(page, ink);
    }

    // Also a light look chosen on it, and one changed to in place.
    await choose(page, 'Rose Dawn Over the Peaks');
    await expect
        .poll(() => shown(page))
        .toEqual(look('rose-dawn', 'rose-dawn'));
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.waitForTimeout(900);
    await expectReadable(page, 'dark');
});

test('a look that cannot be had whole is not shown', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'light' });
    await page.goto('/');
    await settle(page);

    // Its colours missing from the answer, as much as no answer at all.
    for (const answer of ['empty', 'none'] as const) {
        await page.route('**/themes/blue-hour/manifest*', async (route) => {
            if (answer === 'none') {
                await route.abort();

                return;
            }

            const response = await route.fetch();
            await route.fulfill({
                response,
                json: { ...(await response.json()), css: '' },
            });
        });
        await page.emulateMedia({ colorScheme: 'dark' });
        await page.waitForTimeout(1200);
        expect(await shown(page)).toEqual(look('morning-mist'));
        await expectReadable(page, 'dark');
        await page.unroute('**/themes/blue-hour/manifest*');
        await page.emulateMedia({ colorScheme: 'light' });
    }
});

test('with the system’s own contrast colours the words are the system’s', async ({
    page,
    browserName,
}) => {
    test.skip(browserName === 'webkit', 'WebKit has no such mode');

    await page.emulateMedia({ forcedColors: 'active', colorScheme: 'dark' });
    await page.goto('/');
    await settle(page);

    const colours = await page.evaluate(() => {
        const probe = document.createElement('p');
        probe.style.color = 'CanvasText';
        document.body.append(probe);
        const system = getComputedStyle(probe).color;
        probe.remove();

        return {
            system,
            headline: getComputedStyle(document.querySelector('h1')!).color,
        };
    });
    expect(colours.headline).toBe(colours.system);
});
