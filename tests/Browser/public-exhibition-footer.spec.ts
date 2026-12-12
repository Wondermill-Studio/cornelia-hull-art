import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { settle } from './support';

/**
 * The footer under a sparse exhibition (AU-41, final refinement package
 * B4a; the owner's threshold, `D-258`): with six pieces or fewer the
 * gallery ends soon after the scenery at its head, and the footer's
 * painting would sit close under it, so the footer puts its painting away
 * and keeps its links, the theme dot and the copyright line; with seven or
 * more it keeps its painting, at every width. The page says how much it
 * shows (ExhibitionPage `count`); nothing is measured.
 *
 * The sample pieces leave no choice of filters with so few pieces that
 * can be relied on (other tests add pieces meanwhile), so the gallery is
 * answered with its first few pieces, in the page it is first given and
 * in the visits after it, as public-gallery.spec.ts gives it none.
 *
 * Other tests put pages on the site meanwhile too, and each has a link in
 * the footer: in a run of everything there are fifteen and more, in rows
 * that make any footer tall. So every page here is answered with the
 * first few of its footer's links, as a site has.
 */

/**
 * How many pieces the gallery's first batch is answered with; `null` for
 * all it has. With `more`, the gallery is told there are more to come, and
 * the next batch is answered as the site has it (progressive loading).
 */
type Answer = { count: number | null; more?: boolean };

type Held = { props: Record<string, unknown> };

/** As many links as a footer has on a site, not in a run of every test. */
const FOOTER_LINKS = 4;

function trimmed<T extends Held>(held: T, count: number, more = false): T {
    const pieces = held.props.pieces;

    if (!Array.isArray(pieces)) {
        return held;
    }

    held.props.pieces = pieces.slice(0, count);
    held.props.pagination = more
        ? held.props.pagination
        : {
              ...(held.props.pagination as Record<string, unknown>),
              total: Math.min(count, pieces.length),
              nextHref: null,
              previousHref: null,
          };

    return held;
}

function fewerLinks<T extends Held>(held: T): T {
    const site = held.props.site as { footer?: unknown } | undefined;

    if (site && Array.isArray(site.footer)) {
        site.footer = site.footer.slice(0, FOOTER_LINKS);
    }

    return held;
}

async function answerPages(page: Page): Promise<Answer> {
    const answer: Answer = { count: null };

    await page.route('**/*', async (route) => {
        const request = route.request();
        const visit = request.headers()['x-inertia'] !== undefined;

        if (
            request.method() !== 'GET' ||
            (!visit && request.resourceType() !== 'document')
        ) {
            await route.continue();

            return;
        }

        const url = new URL(request.url());
        // The first batch only: a later one (`?page=`) is the site's own.
        const count =
            url.pathname === '/gallery' && !url.searchParams.has('page')
                ? answer.count
                : null;
        const less = <T extends Held>(held: T): T =>
            fewerLinks(
                count === null ? held : trimmed(held, count, answer.more),
            );
        const response = await route.fetch();
        const type = response.headers()['content-type'] ?? '';

        if (visit && type.includes('json')) {
            await route.fulfill({
                response,
                json: less(await response.json()),
            });

            return;
        }

        if (!visit && type.includes('html')) {
            const html = await response.text();
            const changed = html.replace(
                /(<script[^>]*data-page[^>]*>)([\s\S]*?)(<\/script>)/,
                (_whole, open: string, data: string, close: string) =>
                    open +
                    JSON.stringify(less(JSON.parse(data))).replace(
                        /</g,
                        '\\u003c',
                    ) +
                    close,
            );

            if (count !== null) {
                expect(changed).not.toBe(html);
            }

            await route.fulfill({ response, body: changed });

            return;
        }

        await route.fulfill({ response });
    });

    return answer;
}

type Foot = {
    /** The widths at which the exhibition is sparse, or null when at none. */
    sparse: string | null;
    changed: boolean;
    height: number;
    /** The least height its style gives it, in pixels. */
    floor: number;
    /** The room its words take, with the space kept above and below them. */
    words: number;
    /** The opacity of the footer's painting. */
    painting: number;
    /** Whether the footer's height would change gradually. */
    gradual: boolean;
};

function foot(page: Page): Promise<Foot> {
    return page.evaluate(() => {
        const footer = document.querySelector<HTMLElement>(
            'footer[data-scenery]',
        );
        const stage = footer?.querySelector<HTMLElement>('.scenery-stage');

        if (!footer || !stage) {
            throw new Error('There is no footer with scenery.');
        }

        const style = getComputedStyle(footer);
        const words = footer.querySelector<HTMLElement>(
            ':scope > :not(.scenery-stage)',
        );

        return {
            sparse:
                document
                    .querySelector('[data-exhibition-sparse]')
                    ?.getAttribute('data-exhibition-sparse') ?? null,
            changed:
                document.querySelector('[data-exhibition-changed]') !== null,
            height: footer.getBoundingClientRect().height,
            floor: parseFloat(style.minHeight) || 0,
            words:
                (words?.getBoundingClientRect().height ?? 0) +
                parseFloat(style.paddingTop) +
                parseFloat(style.paddingBottom),
            painting: Number(getComputedStyle(stage).opacity),
            gradual: style.transitionDuration
                .split(',')
                .some((one) => parseFloat(one) > 0),
        };
    });
}

/** The footer's parts that are for use: always there, and within reach. */
async function expectUsable(page: Page): Promise<void> {
    const footer = page.locator('footer[data-scenery]');
    const links = footer
        .getByRole('navigation', { name: 'Footer' })
        .getByRole('link');

    expect(await links.count()).toBeGreaterThan(1);

    for (const link of await links.all()) {
        await expect(link).toBeVisible();
    }

    await links.first().focus();
    await expect(links.first()).toBeFocused();

    const dot = footer.getByRole('button', { name: /theme/i });
    await expect(dot).toBeVisible();
    await dot.focus();
    await expect(dot).toBeFocused();
    await expect(footer.getByText(/^©/)).toBeVisible();

    // All of it inside the footer, none of it cut off by its edge.
    const inside = await footer.evaluate((element) => {
        const box = element.getBoundingClientRect();

        return Array.from(element.querySelectorAll('a, button, p')).every(
            (one) => {
                const own = one.getBoundingClientRect();

                return own.top >= box.top && own.bottom <= box.bottom + 1;
            },
        );
    });
    expect(inside).toBe(true);
}

/**
 * Chooses in the gallery's first filter menu: an Inertia visit. A visit
 * that lands meanwhile makes the page anew and closes the menu, so the
 * menu is opened again until the choice can be pressed.
 */
async function choose(page: Page, name: RegExp): Promise<void> {
    const item = page.getByRole('menuitemradio', { name }).first();

    await expect(async () => {
        if (!(await item.isVisible())) {
            await page
                .getByRole('group', { name: 'Filter the gallery' })
                .getByRole('button')
                .first()
                .click({ timeout: 2_000 });
        }

        await item.click({ timeout: 2_000 });
    }).toPass({ timeout: 30_000 });
}

/** The footer's name for the width of this window (app.css). */
function width(page: Page): 'phone' | 'tablet' | 'desktop' {
    const wide = page.viewportSize()?.width ?? 0;

    return wide < 640 ? 'phone' : wide < 1024 ? 'tablet' : 'desktop';
}

/**
 * The plain footer is as tall as its words, over a low floor; the painted
 * one much taller. How tall the words are is the window's and the
 * browser's affair: four links are one row on a desktop, two on a phone
 * 412 pixels wide and three on one of 393 (the phone WebKit is given), so
 * a plain footer is told by having nothing over its words but that floor,
 * not by a height in pixels.
 */
const FLOOR = 150;
const PAINTED = 300;

function isPlain(now: Foot): boolean {
    return (
        now.floor <= FLOOR && now.height <= Math.max(now.floor, now.words) + 1
    );
}

// A page the site asked for itself (the next batch, a prefetch) may still
// be on its way through `answerPages` when a test has finished; its
// answer is gone with the page, and that is not the test's to report.
test.afterEach(async ({ page }) => {
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('the footer keeps its painting under a full gallery and on other pages', async ({
    page,
}) => {
    await answerPages(page);
    await page.goto('/gallery');
    await settle(page);
    const gallery = await foot(page);
    expect(gallery.sparse).toBeNull();
    expect(gallery.painting).toBe(1);
    expect(gallery.height).toBeGreaterThanOrEqual(PAINTED);
    await expectUsable(page);

    // Pages with no scenery at their head are never an exhibition's
    // concern: their footer is as the layout has it, however short they
    // are.
    for (const path of ['/', '/contact']) {
        await page.goto(path);
        await settle(page);
        const other = await foot(page);
        expect(other.sparse, path).toBeNull();
        expect(other.painting, path).toBe(1);
        expect(other.height, path).toBeGreaterThanOrEqual(200);
    }
});

// Six pieces or fewer at every width; seven or more keep the painting.
for (const { count, sparse } of [
    { count: 0, sparse: 'phone tablet desktop' },
    { count: 1, sparse: 'phone tablet desktop' },
    { count: 3, sparse: 'phone tablet desktop' },
    { count: 6, sparse: 'phone tablet desktop' },
    { count: 7, sparse: null },
    { count: 12, sparse: null },
]) {
    test(`a gallery of ${count} arrives with its footer already in place: ${sparse === null ? 'painted' : `plain on a ${sparse.replaceAll(' ', ', ')}`}`, async ({
        page,
    }) => {
        const answer = await answerPages(page);
        answer.count = count;

        // The footer's height in every frame from its first: it arrives
        // as it will stay, without growing or shrinking into place.
        await page.addInitScript(() => {
            const heights: number[] = [];
            (window as unknown as { footHeights: number[] }).footHeights =
                heights;
            const look = () => {
                const footer = document.querySelector('footer[data-scenery]');

                if (footer) {
                    heights.push(
                        Math.round(footer.getBoundingClientRect().height),
                    );
                }

                if (heights.length < 90) {
                    requestAnimationFrame(look);
                }
            };
            requestAnimationFrame(look);
        });

        await page.goto('/gallery');
        await settle(page);
        await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(
            count,
        );

        const plain = sparse?.split(' ').includes(width(page)) ?? false;
        const now = await foot(page);
        expect(now.sparse).toBe(sparse);
        expect(now.changed).toBe(false);
        expect(now.gradual).toBe(false);
        expect(now.painting).toBe(plain ? 0 : 1);

        if (plain) {
            expect(isPlain(now), JSON.stringify(now)).toBe(true);
        } else {
            expect(now.height).toBeGreaterThanOrEqual(PAINTED);
        }

        await page.waitForFunction(
            () =>
                (window as unknown as { footHeights: number[] }).footHeights
                    .length >= 30,
        );
        const heights = await page.evaluate(() =>
            Array.from(
                new Set(
                    (window as unknown as { footHeights: number[] })
                        .footHeights,
                ),
            ),
        );
        expect(heights).toEqual([Math.round(now.height)]);

        await expectUsable(page);
        expect(
            await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            ),
        ).toBeLessThanOrEqual(0);
    });
}

test('the footer follows the filters: plain with a handful, its painting back with more, gradually and without losing its links', async ({
    page,
}) => {
    const answer = await answerPages(page);

    await page.goto('/gallery');
    await settle(page);
    const footer = page.locator('footer[data-scenery]');
    const link = await footer
        .getByRole('navigation', { name: 'Footer' })
        .getByRole('link')
        .first()
        .elementHandle();
    expect((await foot(page)).painting).toBe(1);

    // A choice that leaves two: six or fewer, at every width.
    answer.count = 2;
    await choose(page, /^(?!All)/);
    await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(2);
    const during = await foot(page);
    expect(during.sparse).toBe('phone tablet desktop');
    expect(during.changed).toBe(true);
    expect(during.gradual).toBe(true);
    await expect
        .poll(async () => (await foot(page)).painting, { timeout: 3_000 })
        .toBe(0);
    await expect
        .poll(async () => isPlain(await foot(page)), { timeout: 3_000 })
        .toBe(true);
    // The same footer, not another put in its place.
    expect(await link?.evaluate((node) => node.isConnected)).toBe(true);
    await expectUsable(page);

    // Everything again: the painting comes back.
    answer.count = null;
    await choose(page, /^All/);
    await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(24);
    expect((await foot(page)).sparse).toBeNull();
    await expect
        .poll(async () => (await foot(page)).painting, { timeout: 3_000 })
        .toBe(1);
    await expect
        .poll(async () => (await foot(page)).height, { timeout: 3_000 })
        .toBeGreaterThanOrEqual(PAINTED);
    expect(await link?.evaluate((node) => node.isConnected)).toBe(true);

    // Two choices one straight after the other settle on the last.
    answer.count = 2;
    await choose(page, /^(?!All)/);
    answer.count = null;
    await choose(page, /^All/);
    await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(24);
    await expect
        .poll(async () => await foot(page), { timeout: 3_000 })
        .toMatchObject({ sparse: null, painting: 1 });
    await expect
        .poll(async () => (await foot(page)).height, { timeout: 3_000 })
        .toBeGreaterThanOrEqual(PAINTED);
    await expectUsable(page);

    // Leaving a sparse gallery for another page: that page's footer is
    // its own, at once.
    answer.count = 1;
    await choose(page, /^(?!All)/);
    await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(1);
    await footer
        .getByRole('navigation', { name: 'Footer' })
        .getByRole('link', { name: 'Contact' })
        .click();
    await expect(page).toHaveURL(/\/contact$/);
    await settle(page);
    await expect
        .poll(async () => await foot(page), { timeout: 3_000 })
        .toMatchObject({ sparse: null, changed: false, painting: 1 });
});

/** Waits for the footer to come to rest painted, at its full height. */
async function expectPainted(page: Page): Promise<void> {
    await expect
        .poll(async () => await foot(page), { timeout: 3_000 })
        .toMatchObject({ sparse: null, painting: 1 });
    await expect
        .poll(async () => (await foot(page)).height, { timeout: 3_000 })
        .toBeGreaterThanOrEqual(PAINTED);
}

/** Waits for the footer to come to rest plain. */
async function expectPlain(page: Page): Promise<void> {
    await expect
        .poll(async () => await foot(page), { timeout: 3_000 })
        .toMatchObject({ sparse: 'phone tablet desktop', painting: 0 });
    await expect
        .poll(async () => isPlain(await foot(page)), { timeout: 3_000 })
        .toBe(true);
}

test('between six and seven pieces the footer changes, both ways and on quick changes', async ({
    page,
}) => {
    const answer = await answerPages(page);
    const tiles = page.locator('main a[href^="/artwork/"]');

    answer.count = 7;
    await page.goto('/gallery');
    await settle(page);
    await expect(tiles).toHaveCount(7);
    expect((await foot(page)).sparse).toBeNull();
    expect((await foot(page)).painting).toBe(1);
    const link = await page
        .locator('footer[data-scenery]')
        .getByRole('navigation', { name: 'Footer' })
        .getByRole('link')
        .first()
        .elementHandle();

    // Seven to six: the painting goes, gradually.
    answer.count = 6;
    await choose(page, /^(?!All)/);
    await expect(tiles).toHaveCount(6);
    const down = await foot(page);
    expect(down.sparse).toBe('phone tablet desktop');
    expect(down.changed).toBe(true);
    expect(down.gradual).toBe(true);
    await expectPlain(page);

    // Six to seven: it comes back.
    answer.count = 7;
    await choose(page, /^All/);
    await expect(tiles).toHaveCount(7);
    expect((await foot(page)).gradual).toBe(true);
    await expectPainted(page);

    // Quick changes, one straight after another, settle on the last.
    answer.count = 6;
    await choose(page, /^(?!All)/);
    answer.count = 7;
    await choose(page, /^All/);
    answer.count = 6;
    await choose(page, /^(?!All)/);
    await expect(tiles).toHaveCount(6);
    await expectPlain(page);
    answer.count = 7;
    await choose(page, /^All/);
    answer.count = 6;
    await choose(page, /^(?!All)/);
    answer.count = 7;
    await choose(page, /^All/);
    await expect(tiles).toHaveCount(7);
    await expectPainted(page);

    // The same footer throughout, with its links and dot in reach.
    expect(await link?.evaluate((node) => node.isConnected)).toBe(true);
    await expectUsable(page);
});

test('a gallery that arrives with six and loads more gets its painting back', async ({
    page,
}) => {
    const answer = await answerPages(page);
    answer.count = 6;
    answer.more = true;
    const tiles = page.locator('main a[href^="/artwork/"]');

    // Every state the mark goes through, from the first: on a phone the
    // next batch is asked for at once, before a test could look.
    await page.addInitScript(() => {
        const states: (string | null)[] = [];
        (window as unknown as { sparseStates: typeof states }).sparseStates =
            states;
        new MutationObserver(() => {
            const now =
                document
                    .querySelector('[data-exhibition-sparse]')
                    ?.getAttribute('data-exhibition-sparse') ?? null;

            if (states.at(-1) !== now) {
                states.push(now);
            }
        }).observe(document, {
            subtree: true,
            attributes: true,
            childList: true,
            attributeFilter: ['data-exhibition-sparse'],
        });
    });

    await page.goto('/gallery');
    await settle(page);
    // The next batch is asked for by itself once "More pieces" is near:
    // at once on a phone, where six tiles are short; on a wide screen
    // their columns are tall and she scrolls down to it first.
    await page
        .getByRole('link', { name: 'More pieces' })
        .scrollIntoViewIfNeeded();
    await expect
        .poll(async () => await tiles.count(), { timeout: 10_000 })
        .toBeGreaterThan(6);
    await expectPainted(page);
    await expectUsable(page);

    // Six first, then more: sparse, then not.
    const states = await page.evaluate(
        () =>
            (window as unknown as { sparseStates: (string | null)[] })
                .sparseStates,
    );
    expect(states.filter((one) => one !== null)).toEqual([
        'phone tablet desktop',
    ]);
    expect(states.at(-1)).toBeNull();
});

test('with reduced motion the footer changes at once', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const answer = await answerPages(page);

    await page.goto('/gallery');
    await settle(page);
    answer.count = 2;
    await choose(page, /^(?!All)/);
    await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(2);

    const now = await foot(page);
    expect(now.sparse).toBe('phone tablet desktop');
    expect(now.gradual).toBe(false);
    expect(now.painting).toBe(0);
    expect(isPlain(now), JSON.stringify(now)).toBe(true);
});
