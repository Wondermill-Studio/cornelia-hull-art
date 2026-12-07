import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { createPage, uniqueTitle } from './saving';
import { settle, watchForProblems } from './support';

/**
 * Transitions between the public pages (docs/motion.md), with the sample
 * pieces on the site (public.setup.ts). These check what a visitor is left
 * with, never how long anything takes: one page on the screen, whole and
 * usable, whatever she did on the way there.
 */

type Shown = {
    /** The pages in <main>: their component and whether they are leaving. */
    frames: { identity: string; leaving: boolean }[];
    /** Opacity of the page's heading, through everything around it. */
    opacity: number;
    headings: number;
    /** Page transitions begun since the document loaded. */
    transitions: number;
    /** Whether anything on the way to the heading is out of reach. */
    inert: boolean;
};

function shown(page: Page): Promise<Shown> {
    return page.evaluate(() => {
        const heading = document.querySelector('main h1');
        let opacity = heading ? 1 : 0;
        let inert = false;

        for (
            let element: Element | null = heading;
            element;
            element = element.parentElement
        ) {
            opacity *= Number(getComputedStyle(element).opacity);
            inert ||= (element as HTMLElement).inert;
        }

        return {
            frames: Array.from(
                document.querySelectorAll<HTMLElement>('[data-page-frame]'),
                (frame) => ({
                    identity: frame.dataset.pageFrame ?? '',
                    leaving: 'leaving' in frame.dataset,
                }),
            ),
            opacity,
            headings: document.querySelectorAll('main h1').length,
            transitions: Number(
                document.querySelector<HTMLElement>('[data-page-transitions]')
                    ?.dataset.pageTransitions,
            ),
            inert,
        };
    });
}

/**
 * Waits until exactly one page is in <main>: the one named, fully there
 * and within reach, with nothing of another page left behind.
 */
async function arrived(page: Page, identity: string): Promise<Shown> {
    await expect
        .poll(async () => {
            const now = await shown(page);

            return {
                frames: now.frames,
                opacity: now.opacity,
                headings: now.headings,
                inert: now.inert,
            };
        })
        .toEqual({
            frames: [{ identity, leaving: false }],
            opacity: 1,
            headings: 1,
            inert: false,
        });

    return shown(page);
}

/** Marks the header and footer, to tell later whether they were rebuilt. */
async function markShell(page: Page): Promise<void> {
    await page.evaluate(() => {
        for (const part of document.querySelectorAll<HTMLElement>(
            'body header, body footer',
        )) {
            part.dataset.kept = 'yes';
        }
    });
}

async function shellKept(page: Page): Promise<boolean> {
    return page.evaluate(() =>
        ['body header', 'body footer'].every(
            (selector) =>
                document.querySelector<HTMLElement>(selector)?.dataset.kept ===
                'yes',
        ),
    );
}

const heron = 'main a[href="/artwork/heron-at-first-light"]';

test('home, gallery, a piece, then back and forward: one page each time, in the same shell', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/');
    await settle(page);
    const first = await arrived(page, 'site/home');
    expect(first.transitions).toBe(0);
    await markShell(page);

    await page.getByRole('link', { name: 'Enter the gallery' }).click();
    await expect(page).toHaveURL(/\/gallery$/);
    await arrived(page, 'site/gallery');
    await expect(
        page.getByRole('heading', { level: 1, name: 'Gallery' }),
    ).toBeVisible();

    await page.locator(heron).first().click();
    await expect(page).toHaveURL(/\/artwork\/heron-at-first-light$/);
    await arrived(page, 'site/artwork');
    await expect(
        page.getByRole('heading', { level: 1, name: 'Heron at First Light' }),
    ).toBeVisible();
    // The page that arrived is the one in use.
    await expect(page.getByRole('link', { name: /Zoom in/ })).toBeEnabled();

    await page.goBack();
    await expect(page).toHaveURL(/\/gallery$/);
    await arrived(page, 'site/gallery');

    await page.goBack();
    await expect(page).toHaveURL(/\/$/);
    await arrived(page, 'site/home');

    await page.goForward();
    await expect(page).toHaveURL(/\/gallery$/);
    const last = await arrived(page, 'site/gallery');

    expect(last.transitions).toBe(5);
    // The header and footer were there throughout: never built again.
    expect(await shellKept(page)).toBe(true);
    await expect(page.getByRole('banner')).toHaveCount(1);
    await expect(page.getByRole('contentinfo')).toHaveCount(1);
    await expect(page.getByRole('main')).toHaveCount(1);
    expect(problems).toEqual([]);
});

test('going somewhere else before a page has arrived leaves only the last page', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/');
    await settle(page);
    await arrived(page, 'site/home');

    // To the gallery, home again by the wordmark, and to the gallery
    // again, without waiting for any of them.
    const enter = page.getByRole('link', { name: 'Enter the gallery' });
    await enter.click({ noWaitAfter: true });
    await expect(page).toHaveURL(/\/gallery$/);
    await page
        .getByRole('banner')
        .getByRole('link', { name: 'Cornelia Hull' })
        .click({ noWaitAfter: true });
    await expect(page).toHaveURL(/\/$/);
    await page
        .getByRole('link', { name: 'Enter the gallery' })
        .click({ noWaitAfter: true });
    await expect(page).toHaveURL(/\/gallery$/);
    // And straight back and forward through history.
    await page.goBack({ waitUntil: 'commit' });
    await page.goForward({ waitUntil: 'commit' });

    await expect(page).toHaveURL(/\/gallery$/);
    await arrived(page, 'site/gallery');
    await expect(
        page.getByRole('heading', { level: 1, name: 'Gallery' }),
    ).toBeVisible();
    await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(24);
    expect(problems).toEqual([]);
});

test('an address opened directly shows its page at once, with no entrance', async ({
    page,
}) => {
    await page.goto('/artwork/heron-at-first-light', {
        waitUntil: 'domcontentloaded',
    });
    await page.locator('main h1').waitFor();

    // As first drawn: nothing hidden, nothing waiting on an animation.
    const first = await shown(page);
    expect(first.frames).toEqual([
        {
            identity: 'site/artwork',
            leaving: false,
        },
    ]);
    expect(first.opacity).toBe(1);
    expect(first.transitions).toBe(0);
    expect(
        await page.evaluate(
            () =>
                Array.from(
                    document.querySelectorAll<HTMLElement>('main [style]'),
                ).filter((element) => {
                    const style = getComputedStyle(element);

                    return (
                        Number(style.opacity) < 1 || style.transform !== 'none'
                    );
                }).length,
        ),
    ).toBe(0);
});

test('a filter and more pieces are the same page: no page transition plays', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/gallery');
    await settle(page);
    const before = await arrived(page, 'site/gallery');
    await page.evaluate(() => {
        document.querySelector<HTMLElement>('[data-page-frame]')!.dataset.kept =
            'yes';
    });

    await page
        .getByRole('navigation', { name: 'Collections' })
        .getByRole('link', { name: /^Stones/ })
        .click();
    await expect(page).toHaveURL(/\/gallery\?collection=stones$/);
    await expect(page.getByRole('status')).toContainText('Stones');

    // The same page, still there: not replaced, not leaving, not hidden.
    const filtered = await shown(page);
    expect(filtered.transitions).toBe(before.transitions);
    expect(filtered.frames).toEqual([
        { identity: 'site/gallery', leaving: false },
    ]);
    expect(filtered.opacity).toBe(1);

    await page
        .getByRole('navigation', { name: 'Collections' })
        .getByRole('link', { name: /^All/ })
        .click();
    await expect(page).toHaveURL(/\/gallery$/);

    // More pieces, by the link.
    const cards = page.locator('main a[href^="/artwork/"]');
    await expect(cards).toHaveCount(24);
    await page.getByRole('link', { name: 'More pieces' }).click();
    await expect.poll(() => cards.count()).toBeGreaterThan(24);

    const more = await shown(page);
    expect(more.transitions).toBe(before.transitions);
    expect(more.opacity).toBe(1);
    expect(
        await page.evaluate(
            () =>
                document.querySelector<HTMLElement>('[data-page-frame]')
                    ?.dataset.kept,
        ),
    ).toBe('yes');

    // Another page does count, so the count above means something.
    await cards.first().click();
    await expect(page).toHaveURL(/\/artwork\//);
    await expect
        .poll(async () => (await shown(page)).transitions)
        .toBe(before.transitions + 1);
    expect(problems).toEqual([]);
});

test('while a slow page is on its way, the page she is on stays in use', async ({
    page,
}) => {
    await page.goto('/');
    await settle(page);
    await arrived(page, 'site/home');

    // Hold the gallery's answer until the test lets it go.
    let release = () => {};
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route('**/gallery', async (route) => {
        await held;
        await route.continue();
    });

    await page
        .getByRole('link', { name: 'Enter the gallery' })
        .click({ noWaitAfter: true });

    // Nothing has left or dimmed, and the page still answers.
    const waiting = await shown(page);
    expect(waiting.frames).toEqual([{ identity: 'site/home', leaving: false }]);
    expect(waiting.opacity).toBe(1);
    expect(waiting.inert).toBe(false);
    await expect(
        page.getByRole('link', { name: 'Enter the gallery' }),
    ).toBeEnabled();

    release();
    await expect(page).toHaveURL(/\/gallery$/);
    await arrived(page, 'site/gallery');
});

test('scroll goes to the top of a new page and back to her place on Back; focus is never left behind', async ({
    page,
}) => {
    await page.goto('/gallery');
    await settle(page);
    await arrived(page, 'site/gallery');

    // By keyboard, from a piece some way down the page.
    const card = page.locator('main a[href^="/artwork/"]').nth(9);
    await card.scrollIntoViewIfNeeded();
    await card.focus();
    const place = await page.evaluate(() => window.scrollY);
    expect(place).toBeGreaterThan(100);
    const href = await card.getAttribute('href');
    // Inertia notes the place a tenth of a second after scrolling stops. A
    // visit begun and answered inside that tenth loses it (Inertia's own
    // behaviour, reproduced apart from this test), so wait for the note.
    await expect
        .poll(() =>
            page.evaluate(
                () =>
                    (
                        window.history.state as {
                            documentScrollPosition?: { top: number };
                        } | null
                    )?.documentScrollPosition?.top ?? 0,
            ),
        )
        .toBe(place);

    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(new RegExp(`${href}$`));
    await arrived(page, 'site/artwork');
    expect(await page.evaluate(() => window.scrollY)).toBe(0);

    // Focus left the page that went and is on the new page's <main>;
    // Tab goes on from the top of it.
    await expect(page.getByRole('main')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(
        page
            .getByRole('navigation', { name: 'Breadcrumb' })
            .getByRole('link')
            .first(),
    ).toBeFocused();

    await page.goBack();
    await expect(page).toHaveURL(/\/gallery$/);
    await arrived(page, 'site/gallery');
    await expect
        .poll(() => page.evaluate(() => window.scrollY))
        .toBeGreaterThan(place - 3);
    expect(await page.evaluate(() => window.scrollY)).toBeLessThan(place + 3);
});

test('after arriving from the gallery, the views and zoom work by keyboard', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/gallery?collection=stones&subject=wildlife');
    await settle(page);
    await page.locator(heron).first().click();
    await arrived(page, 'site/artwork');

    const radios = page
        .getByRole('radiogroup', { name: 'Views of this piece' })
        .getByRole('radio');
    const caption = page.locator('main article figure figcaption').first();
    await radios.first().focus();
    await page.keyboard.press('ArrowRight');
    await expect(radios.nth(1)).toBeFocused();
    await expect(radios.nth(1)).toHaveAttribute('aria-checked', 'true');
    await expect(caption).toContainText('Reverse · view 2 of 3');

    const zoom = page.getByRole('link', { name: /Zoom in/ });
    await zoom.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', {
        name: /Heron at First Light, Reverse/,
    });
    await expect(dialog).toBeVisible();
    // Focus is inside the dialog while it is open.
    expect(
        await dialog.evaluate((element) =>
            element.contains(document.activeElement),
        ),
    ).toBe(true);
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(zoom).toBeFocused();

    expect(problems).toEqual([]);
});

test('one of her own pages takes the default transition and comes back whole', async ({
    page,
    request,
}, testInfo) => {
    const title = uniqueTitle(testInfo, 'Motion page');
    const stored = await createPage(request, { title, status: 'published' });
    const identity = 'site/page';

    await page.goto(`/${stored.slug}`);
    await settle(page);
    await arrived(page, identity);

    await page
        .getByRole('banner')
        .getByRole('link', { name: 'Cornelia Hull' })
        .click();
    await expect(page).toHaveURL(/\/$/);
    await arrived(page, 'site/home');

    await page.goBack();
    await arrived(page, identity);
    await expect(
        page.getByRole('heading', { level: 1, name: title }),
    ).toBeVisible();
});

test.describe('with reduced motion', () => {
    test.use({ contextOptions: { reducedMotion: 'reduce' } });

    test('pages change at once: nothing fades, moves or waits', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/');
        await settle(page);
        await arrived(page, 'site/home');

        // Watch every frame from the click on: no page may ever be shown
        // partly transparent or moved, and none may linger.
        await page.evaluate(() => {
            const seen = { dimmed: 0, moved: 0, together: 0 };
            (window as unknown as { seen: typeof seen }).seen = seen;

            const look = () => {
                const frames = document.querySelectorAll('[data-page-frame]');

                if (frames.length > 1) {
                    seen.together++;
                }

                for (const element of document.querySelectorAll<HTMLElement>(
                    '[data-page-frame], [data-page-frame] [style]',
                )) {
                    const style = getComputedStyle(element);

                    if (Number(style.opacity) < 1) {
                        seen.dimmed++;
                    }
                    if (
                        style.transform !== 'none' &&
                        !/matrix\(1(\.035)?, 0, 0, 1(\.035)?, 0, -18\)/.test(
                            style.transform,
                        )
                    ) {
                        seen.moved++;
                    }
                }

                requestAnimationFrame(look);
            };

            requestAnimationFrame(look);
        });

        await page.getByRole('link', { name: 'Enter the gallery' }).click();
        await expect(page).toHaveURL(/\/gallery$/);
        await arrived(page, 'site/gallery');
        await page.locator(heron).first().click();
        await arrived(page, 'site/artwork');
        await page.goBack();
        await arrived(page, 'site/gallery');

        expect(
            await page.evaluate(
                () => (window as unknown as { seen: unknown }).seen,
            ),
        ).toEqual({ dimmed: 0, moved: 0, together: 0 });
        expect(await page.evaluate(() => document.getAnimations().length)).toBe(
            0,
        );
        expect(problems).toEqual([]);
    });
});

test.describe('the motion reference in the styleguide', () => {
    test.beforeEach(async ({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'behaviour, not layout',
        );
    });

    test('plays every preset and ends with the sample whole', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/styleguide');
        await settle(page);

        const presets = page.getByRole('list', { name: 'Motion presets' });
        const names = [
            'fade',
            'fade-rise',
            'rise',
            'turn-left',
            'turn-right',
            'reveal',
            'none',
        ];
        await expect(presets.getByRole('listitem')).toHaveCount(names.length);

        for (const name of names) {
            const stage = page.locator(`[data-motion-stage="${name}"]`);

            await presets
                .getByRole('button', { name: `Play ${name}`, exact: true })
                .click();
            // The first sample has gone and the second is fully there.
            await expect(stage.locator('[data-motion-sample]')).toHaveCount(1);
            await expect(stage.locator('[data-motion-sample="1"]')).toHaveCSS(
                'opacity',
                '1',
            );
            await expect(stage.locator('[data-motion-sample="1"]')).toHaveCSS(
                'transform',
                'none',
            );
        }

        // Every token has a value in this theme.
        const readouts = page.locator('#motion li code + code');
        expect(await readouts.count()).toBeGreaterThan(15);
        for (const value of await readouts.allInnerTexts()) {
            expect(value.trim()).not.toBe('');
        }

        expect(problems).toEqual([]);
    });

    test('the playground writes out single overrides and replays them', async ({
        page,
    }) => {
        await page.goto('/styleguide');
        await settle(page);

        const playground = page.locator('[data-motion-playground]');
        const output = playground.locator('[data-motion-output]');
        await expect(output).toHaveText(/"preset": "fade-rise"\s*}/);

        await playground
            .getByRole('radiogroup', { name: 'Preset to start from' })
            .getByRole('radio', { name: 'turn-left' })
            .click();
        await expect(output).toContainText('"preset": "turn-left"');
        await expect(output).not.toContainText('enter');

        // Sliders by keyboard; a spring with its settings.
        await playground.getByLabel(/^Rotation:/).focus();
        await page.keyboard.press('ArrowRight');
        await playground.getByLabel(/^Move on a spring/).check();
        await playground.getByLabel(/^Spring stiffness/).focus();
        await page.keyboard.press('ArrowLeft');
        await expect(output).toContainText('"rotate": -13');
        await expect(output).toContainText('"stiffness": 250');
        await expect(output).not.toContainText('"exit"');

        await playground
            .getByRole('radiogroup', { name: 'Half to change' })
            .getByRole('radio', { name: /Leaving/ })
            .click();
        await playground.getByLabel('Direction of travel').selectOption('down');
        await expect(output).toContainText(/"exit": {\s*"direction": "down"/);

        await playground.getByRole('button', { name: 'Replay' }).click();
        const stage = page.locator('[data-motion-stage="playground"]');
        await expect(stage.locator('[data-motion-sample]')).toHaveCount(1);
        await expect(stage.locator('[data-motion-sample="1"]')).toHaveCSS(
            'opacity',
            '1',
        );

        await playground
            .getByRole('button', { name: 'Back to the preset' })
            .click();
        await expect(output).toHaveText(/"preset": "turn-left"\s*}/);
    });
});
