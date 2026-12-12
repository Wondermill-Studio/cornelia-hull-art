import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { newSignedInContext } from './auth';
import { animationFiles, pressMorePieces, whole } from './public-support';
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

/**
 * Presses a gallery tile where a person would: on its name. On a phone the
 * middle of a tile is the row of dots at the foot of its picture, which
 * change the photograph and are not the link, so a press on the tile's
 * middle (what `click()` does by itself) chooses a photograph instead of
 * opening the piece. The name is part of the same link.
 * shop-made-to-order.spec.ts presses a series' tile the same way.
 */
function pressTile(tile: Locator): Promise<void> {
    return tile.locator('[data-tile-title]').click();
}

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

    await pressTile(page.locator(heron).first());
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

    const collection = page
        .getByRole('group', { name: 'Filter the gallery' })
        .getByRole('button', { name: /^Collection/ });
    await collection.click();
    await page.getByRole('menuitemradio', { name: /^Stones/ }).click();
    await expect(page).toHaveURL(/\/gallery\?collection=stones$/);
    await expect(page.getByRole('status')).toContainText('Stones');

    // The same page, still there: not replaced, not leaving, not hidden.
    const filtered = await shown(page);
    expect(filtered.transitions).toBe(before.transitions);
    expect(filtered.frames).toEqual([
        { identity: 'site/gallery', leaving: false },
    ]);
    expect(filtered.opacity).toBe(1);

    await collection.click();
    await page.getByRole('menuitemradio', { name: /^All/ }).click();
    await expect(page).toHaveURL(/\/gallery$/);

    // More pieces, by the link.
    const cards = page.locator('main a[href^="/artwork/"]');
    await expect(cards).toHaveCount(24);
    await pressMorePieces(page);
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
    await pressTile(cards.first());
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
    await pressTile(page.locator(heron).first());
    await arrived(page, 'site/artwork');

    const radios = page
        .getByRole('radiogroup', { name: 'Views of this piece' })
        .getByRole('radio');
    const caption = page.locator('main article figure figcaption').first();
    await radios.first().focus();
    await page.keyboard.press('ArrowRight');
    await expect(radios.nth(1)).toBeFocused();
    await expect(radios.nth(1)).toHaveAttribute('aria-checked', 'true');
    await expect(caption).toContainText('The reeds on the back · view 2 of 3');

    const zoom = page.getByRole('link', { name: /Zoom in/ });
    await zoom.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', {
        name: /Heron at First Light, The reeds on the back/,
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

/*
 * What follows is about behaviour, not layout: on the desktop project only.
 */
test.describe('whatever she does on the way', () => {
    test.beforeEach(async ({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'behaviour, not layout',
        );
    });

    test('a storm of links, Back and Forward leaves one whole page that matches the address', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(String(error)));

        await page.goto('/');
        await settle(page);

        const paths = [
            '/gallery',
            '/contact',
            '/',
            '/artwork/heron-at-first-light',
            '/gallery?page=2',
        ];
        // A fixed sequence of pauses, so a failure can be repeated.
        const pauses = [0, 15, 40, 90, 150, 230, 320, 5, 60, 480, 25, 120];
        let step = 0;
        const pause = () =>
            page.waitForTimeout(pauses[step++ % pauses.length] ?? 0);
        const visit = (path: string) =>
            page.evaluate((path) => {
                // As a visitor's click on a link of the site: an Inertia visit.
                const link =
                    document.querySelector<HTMLAnchorElement>(
                        `header a[href="${path}"], footer a[href="${path}"], main a[href="${path}"]`,
                    ) ?? null;

                if (link) {
                    link.click();

                    return 'link';
                }

                return 'none';
            }, path);

        // Back only while there is a page of the site to go back to.
        const back = async () => {
            const index = await page
                .evaluate(
                    () =>
                        (
                            window as unknown as {
                                navigation?: {
                                    currentEntry?: { index: number };
                                };
                            }
                        ).navigation?.currentEntry?.index ?? 0,
                )
                .catch(() => 0);

            if (index > 1) {
                await page.goBack({ waitUntil: 'commit' }).catch(() => null);
            }
        };

        for (let round = 0; round < 6; round++) {
            for (const path of paths) {
                await visit(path);
                await pause();

                if (step % 3 === 0) {
                    await back();
                    await pause();
                }
                if (step % 5 === 0) {
                    await page
                        .goForward({ waitUntil: 'commit' })
                        .catch(() => null);
                    await pause();
                }
                if (step % 7 === 0) {
                    await back();
                    await back();
                    await pause();
                }
            }

            // (Now and then the storm presses "More pieces" in a gallery that
            // is on its way out. That page loads nothing more: the batch used
            // to be applied to the page that had taken its place, which left
            // the gallery shown under a piece's address for good.)
            const now = await whole(page).catch(async (error: unknown) => {
                // What the address bar, the document and Inertia each say.
                console.log(
                    'after the storm, round',
                    round,
                    JSON.stringify(
                        await page.evaluate(() => {
                            const kept = window.history.state as {
                                page?: { component?: string; url?: string };
                            } | null;

                            return {
                                address: location.pathname + location.search,
                                title: document.title,
                                heading:
                                    document.querySelector('main h1')
                                        ?.textContent ?? null,
                                frame:
                                    document.querySelector<HTMLElement>(
                                        '[data-page-frame]',
                                    )?.dataset.pageFrame ?? null,
                                historyComponent:
                                    typeof kept?.page === 'object'
                                        ? (kept.page.component ?? null)
                                        : typeof kept?.page,
                                historyUrl:
                                    typeof kept?.page === 'object'
                                        ? (kept.page.url ?? null)
                                        : null,
                            };
                        }),
                    ),
                );
                throw error;
            });
            expect(now.frames).toHaveLength(1);
            expect(errors).toEqual([]);

            // The pointer works: a link in the header is followed.
            await page
                .locator('header')
                .getByRole('link', { name: 'Gallery' })
                .first()
                .click();
            await expect(page).toHaveURL(/\/gallery$/);
            await whole(page);
            // And the keyboard is not trapped: Tab reaches a link.
            await page.keyboard.press('Tab');
            expect(
                await page.evaluate(
                    () =>
                        document.activeElement !== null &&
                        document.activeElement !== document.body &&
                        !document.activeElement.closest('[inert]'),
                ),
            ).toBe(true);
        }
    });

    test('Back during an entrance, again and again, ends on the page of the address', async ({
        page,
    }) => {
        // Six rounds of four page changes each: 21 to 26 seconds beside
        // seven other workers, which is too near the 30 a test is given.
        // It once ran to 38 with nothing wrong.
        test.setTimeout(90_000);
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(String(error)));

        await page.goto('/gallery');
        await settle(page);

        for (const wait of [0, 30, 80, 160, 260, 400]) {
            await page
                .locator('main a[href="/artwork/heron-at-first-light"]')
                .first()
                .click();
            await page.waitForURL(/\/artwork\//);
            await page.waitForTimeout(wait);
            await page.goBack({ waitUntil: 'commit' });
            await page.waitForTimeout(wait / 2);
            await page.goForward({ waitUntil: 'commit' });
            await page.waitForTimeout(wait / 3);
            await page.goBack({ waitUntil: 'commit' });
            await expect(page).toHaveURL(/\/gallery$/);
            const now = await whole(page);
            expect(now.title).toContain('Gallery');
        }

        expect(errors).toEqual([]);
    });

    test('after a page change the focus is on <main>, and the skip link still works', async ({
        page,
    }) => {
        await page.goto('/gallery');
        await settle(page);

        const card = page.locator('main a[href^="/artwork/"]').first();
        await card.focus();
        await page.keyboard.press('Enter');
        await page.waitForURL(/\/artwork\//);
        await whole(page);
        await expect(page.getByRole('main')).toBeFocused();
        expect(await page.evaluate(() => window.scrollY)).toBe(0);

        // From the header, the skip link goes to the content.
        await page.locator('header a').first().focus();
        await page.keyboard.press('Shift+Tab');
        await expect(
            page.getByRole('link', { name: 'Skip to content' }),
        ).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/artwork\/[a-z0-9-]+#main$/);
        await whole(page);
        await page.keyboard.press('Tab');
        expect(
            await page.evaluate(
                () => document.activeElement?.closest('main') !== null,
            ),
        ).toBe(true);
    });
});

test.describe('the animation code', () => {
    test.beforeEach(async ({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'behaviour, not layout',
        );
    });

    test('when it cannot be loaded, pages show their content and change at once', async ({
        page,
        request,
    }) => {
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        const { lazy } = await animationFiles(request);
        let refused = 0;
        await page.route(`**${lazy}`, (route) => {
            refused++;

            return route.abort();
        });

        await page.goto('/gallery');
        await expect(page.locator('main h1')).toBeVisible();
        await expect(
            page.locator('main a[href^="/artwork/"]').first(),
        ).toBeVisible();
        await expect.poll(() => refused).toBeGreaterThan(0);
        await whole(page);

        // Pages still change, each whole and in use; nothing waits on an
        // animation that will never run.
        await pressTile(page.locator(heron).first());
        await expect(page).toHaveURL(/\/artwork\/heron-at-first-light$/);
        await whole(page);
        await expect(
            page.getByRole('heading', {
                level: 1,
                name: 'Heron at First Light',
            }),
        ).toBeVisible();
        await page.goBack();
        await expect(page).toHaveURL(/\/gallery$/);
        await whole(page);
        await page
            .getByRole('banner')
            .getByRole('link', { name: 'Cornelia Hull' })
            .click();
        await expect(page).toHaveURL(/\/$/);
        await whole(page);
        expect(errors).toEqual([]);
    });

    test('while it is slow to load, the page is shown and in use, and pages change', async ({
        page,
        request,
    }) => {
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        const { lazy } = await animationFiles(request);
        let release = () => {};
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        let asked = 0;
        await page.route(`**${lazy}`, async (route) => {
            asked++;
            await held;
            await route.continue();
        });

        await page.goto('/gallery');
        await expect(page.locator('main h1')).toBeVisible();
        await expect.poll(() => asked).toBeGreaterThan(0);
        await whole(page);

        await pressTile(page.locator(heron).first());
        await expect(page).toHaveURL(/\/artwork\/heron-at-first-light$/);
        await whole(page);

        // It arrives while she is on a page: nothing on it moves or is
        // built again, and the next change of page is whole as well.
        await page.evaluate(() => {
            document.querySelector<HTMLElement>('main h1')!.dataset.kept =
                'yes';
        });
        const arrived = page.waitForResponse((response) =>
            response.url().endsWith(lazy),
        );
        release();
        await arrived;
        await whole(page);
        await expect(page.locator('main h1')).toHaveAttribute(
            'data-kept',
            'yes',
        );

        await page.goBack();
        await expect(page).toHaveURL(/\/gallery$/);
        await whole(page);
        expect(errors).toEqual([]);
    });

    test('is not loaded by the studio', async ({ browser, request }) => {
        const { all } = await animationFiles(request);
        expect(all.length).toBeGreaterThan(1);

        const context = await newSignedInContext(browser, 'owner');
        const page = await context.newPage();
        const scripts: string[] = [];
        page.on('request', (asked) => {
            if (asked.resourceType() === 'script') {
                scripts.push(new URL(asked.url()).pathname);
            }
        });

        await page.goto('/studio');
        await settle(page);
        await page.goto('/studio/messages');
        await settle(page);
        const preloads = await page.evaluate(() =>
            Array.from(
                document.querySelectorAll<HTMLLinkElement>(
                    'link[rel="modulepreload"]',
                ),
                (link) => new URL(link.href).pathname,
            ),
        );

        expect(scripts.length).toBeGreaterThan(3);
        expect(scripts.filter((path) => all.includes(path))).toEqual([]);
        expect(preloads.filter((path) => all.includes(path))).toEqual([]);
        await context.close();

        // The same list does find them on a public page.
        const visitor = await browser.newPage();
        const loaded: string[] = [];
        visitor.on('request', (asked) => {
            loaded.push(new URL(asked.url()).pathname);
        });
        await visitor.goto('/gallery');
        await settle(visitor);
        await expect
            .poll(() => all.filter((path) => !loaded.includes(path)))
            .toEqual([]);
        await visitor.close();
    });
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
        await pressTile(page.locator(heron).first());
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

    test('the menu, the zoomed picture and the form play no animation and are usable at once', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'sets its own width',
        );

        await page.setViewportSize({ width: 390, height: 800 });
        await page.goto('/');
        await settle(page);

        const watch = () =>
            page.evaluate(() => {
                const seen = { animations: 0, dimmed: 0 };
                (window as unknown as { seen: typeof seen }).seen = seen;
                const until = performance.now() + 900;
                const look = () => {
                    seen.animations += document
                        .getAnimations()
                        .filter(
                            (animation) => animation.playState === 'running',
                        ).length;
                    for (const element of document.querySelectorAll<HTMLElement>(
                        '[role="dialog"], [data-page-frame]',
                    )) {
                        if (Number(getComputedStyle(element).opacity) < 1) {
                            seen.dimmed++;
                        }
                    }
                    if (performance.now() < until) {
                        requestAnimationFrame(look);
                    }
                };
                requestAnimationFrame(look);
            });
        const seen = async () => {
            await page.waitForTimeout(1000);

            return page.evaluate(
                () => (window as unknown as { seen: unknown }).seen,
            );
        };

        await watch();
        await page.getByRole('button', { name: 'Open menu' }).click();
        const menu = page.getByRole('dialog');
        await expect(menu).toBeVisible();
        expect(await seen()).toEqual({ animations: 0, dimmed: 0 });

        await watch();
        await menu.getByRole('link', { name: 'Gallery' }).click();
        await expect(page).toHaveURL(/\/gallery$/);
        expect(await seen()).toEqual({ animations: 0, dimmed: 0 });
        await expect(page.getByRole('dialog')).toHaveCount(0);

        await page.goto('/artwork/heron-at-first-light');
        await settle(page);
        await watch();
        await page.locator('main a[href*="/storage/photos/"]').first().click();
        await expect(page.getByRole('dialog')).toBeVisible();
        expect(await seen()).toEqual({ animations: 0, dimmed: 0 });
        await watch();
        await page.keyboard.press('Escape');
        expect(await seen()).toEqual({ animations: 0, dimmed: 0 });
        await expect(page.getByRole('dialog')).toHaveCount(0);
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

/*
 * With the sample pages of /styleguide/page-motion (not in production):
 * pages in the public layout that do what no real page does yet.
 */
test.describe('a page that is being left, and steps that are one page', () => {
    test.beforeEach(async ({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'behaviour, not layout',
        );
    });

    const sample = 'site/styleguide-page-motion';

    test('a page that fails while it is being left takes nothing with it', async ({
        page,
    }) => {
        const failures: string[] = [];
        page.on('pageerror', (error) => failures.push(String(error)));
        page.on('console', (message) => {
            if (message.type() !== 'error') {
                return;
            }

            failures.push(message.text());

            // An error object that was logged: Chromium's text of the
            // message has its words, Firefox's only says "an object".
            for (const logged of message.args()) {
                void logged
                    .evaluate((value: unknown) =>
                        value instanceof Error ? String(value) : '',
                    )
                    .then((words) => words && failures.push(words))
                    .catch(() => {});
            }
        });

        await page.goto('/styleguide/page-motion/forgetful');
        await settle(page);
        await arrived(page, sample);
        // It reads the page of the address: its own, for now.
        await expect(page.locator('[data-sample-read]')).toHaveText(
            'Read: The forgetful sample',
        );
        expect(failures).toEqual([]);
        await markShell(page);

        await page.getByRole('link', { name: 'Go to the gallery' }).click();
        await expect(page).toHaveURL(/\/gallery$/);

        // The page she went to is there, whole and in use, in the same
        // header and footer; nothing of the failed page is left.
        await arrived(page, 'site/gallery');
        await expect(
            page.getByRole('heading', { level: 1, name: 'Gallery' }),
        ).toBeVisible();
        expect(await shellKept(page)).toBe(true);
        await expect(page.locator('[data-sample-read]')).toHaveCount(0);
        // And it did fail: the sample is the mistake it is meant to be.
        await expect.poll(() => failures.join('\n')).toMatch(/label|undefined/);

        // The site goes on working.
        await pressTile(page.locator(heron).first());
        await expect(page).toHaveURL(/\/artwork\/heron-at-first-light$/);
        await arrived(page, 'site/artwork');
    });

    test('a page that is being left goes on reading its own page, not the one that replaced it', async ({
        page,
    }) => {
        const problems = watchForProblems(page);
        const own = {
            label: 'The own sample',
            url: '/styleguide/page-motion/own',
        };

        await page.goto(own.url);
        await settle(page);
        await arrived(page, sample);
        await expect(page.locator('[data-sample-own]')).toHaveAttribute(
            'data-sample-own-leaving',
            'no',
        );

        // Every state the sample is in from here on, as the document has
        // it after each change: nothing is sampled by the clock.
        await page.evaluate(() => {
            const seen: Record<string, string | undefined>[] = [];
            const note = () => {
                const part =
                    document.querySelector<HTMLElement>('[data-sample-own]');

                if (part) {
                    seen.push({
                        label: part.dataset.sampleOwn,
                        url: part.dataset.sampleOwnUrl,
                        leaving: part.dataset.sampleOwnLeaving,
                    });
                }
            };

            note();
            new MutationObserver(note).observe(document.body, {
                subtree: true,
                childList: true,
                attributes: true,
            });
            Object.assign(window, { sampleSeen: seen });
        });

        await page.getByRole('link', { name: 'Go to the gallery' }).click();
        await expect(page).toHaveURL(/\/gallery$/);
        await arrived(page, 'site/gallery');

        const seen = await page.evaluate(
            () =>
                (
                    window as unknown as {
                        sampleSeen: Record<string, string | undefined>[];
                    }
                ).sampleSeen,
        );
        const states = Array.from(
            new Set(seen.map((state) => JSON.stringify(state))),
            (state) => JSON.parse(state) as Record<string, string>,
        );

        // It was seen while leaving, and was its own page throughout.
        expect(states).toEqual([
            { ...own, leaving: 'no' },
            { ...own, leaving: 'yes' },
        ]);
        expect(problems).toEqual([]);
    });

    test('steps in one group are one page: what was typed stays and no transition plays', async ({
        page,
    }) => {
        const problems = watchForProblems(page);
        const note = page.getByLabel('A note kept from step to step');
        const kept = () =>
            page.evaluate(
                () =>
                    document.querySelector<HTMLElement>('[data-page-frame]')
                        ?.dataset.kept,
            );

        await page.goto('/styleguide/page-motion/steps/1');
        await settle(page);
        const before = await arrived(page, sample);
        await page.evaluate(() => {
            document.querySelector<HTMLElement>(
                '[data-page-frame]',
            )!.dataset.kept = 'yes';
        });
        await note.fill('kept from the first step');

        for (const step of [2, 3]) {
            await page.getByRole('button', { name: 'Next step' }).click();
            await expect(page).toHaveURL(
                new RegExp(`/styleguide/page-motion/steps/${step}$`),
            );
            await expect(
                page.getByRole('heading', {
                    level: 1,
                    name: `Step ${step} of 3`,
                }),
            ).toBeVisible();

            // The same page, still there, with what she typed.
            const now = await shown(page);
            expect(now.transitions).toBe(before.transitions);
            expect(now.frames).toEqual([{ identity: sample, leaving: false }]);
            expect(now.opacity).toBe(1);
            expect(await kept()).toBe('yes');
            await expect(note).toHaveValue('kept from the first step');
        }

        // Back is the same page too.
        await page.goBack();
        await expect(page).toHaveURL(/\/styleguide\/page-motion\/steps\/2$/);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Step 2 of 3' }),
        ).toBeVisible();
        expect((await shown(page)).transitions).toBe(before.transitions);
        expect(await kept()).toBe('yes');

        // Another page does count, so the count above means something.
        await page.getByRole('link', { name: 'Go to the gallery' }).click();
        await expect(page).toHaveURL(/\/gallery$/);
        await arrived(page, 'site/gallery');
        expect((await shown(page)).transitions).toBe(before.transitions + 1);
        expect(problems).toEqual([]);
    });
});
