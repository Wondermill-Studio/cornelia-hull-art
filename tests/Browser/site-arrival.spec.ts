import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { settle, watchForProblems } from './support';

/**
 * What covers a public page while it is put together for the first time
 * (resources/views/arrival.blade.php): gone as soon as the first view is
 * ready, never in the way, and never able to keep a visitor out.
 */

const arrival = (page: Page) => page.locator('[data-arrival]');

/** When it was taken away, in milliseconds from the start of the load. */
async function watchTheEnd(page: Page): Promise<() => Promise<number | null>> {
    await page.addInitScript(() => {
        const state = window as unknown as { __gone: number | null };
        state.__gone = null;
        let seen = false;

        const look = () => {
            const there = document.querySelector('[data-arrival]') !== null;
            seen ||= there;

            if (seen && !there) {
                state.__gone = performance.now();

                return;
            }

            requestAnimationFrame(look);
        };
        requestAnimationFrame(look);
    });

    return () =>
        page.evaluate(
            () => (window as unknown as { __gone: number | null }).__gone,
        );
}

test('it lifts when the first view is ready, and does not come again between pages @gate', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/', { waitUntil: 'commit' });
    await settle(page);
    await expect(arrival(page)).toHaveCount(0);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

    await page.evaluate(() => {
        const state = window as unknown as { __again: boolean };
        state.__again = false;
        new MutationObserver(() => {
            state.__again ||= document.querySelector('[data-arrival]') !== null;
        }).observe(document, { childList: true, subtree: true });
    });
    await page.getByRole('link', { name: 'Enter the gallery' }).click();
    await expect(page).toHaveURL(/\/gallery$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Gallery');
    expect(
        await page.evaluate(
            () => (window as unknown as { __again: boolean }).__again,
        ),
    ).toBe(false);

    expect(problems).toEqual([]);
});

test('a painting and typefaces that never come hold it back a second and no more', async ({
    page,
}) => {
    const gone = await watchTheEnd(page);

    // Asked for and never answered.
    await page.route(/\/themes\/.*\/hero|\.woff2?$/, () => undefined);
    await page.goto('/', { waitUntil: 'commit' });
    await expect(page.getByRole('heading', { level: 1 })).toBeAttached();
    const ready = await page.evaluate(() => performance.now());
    await expect(arrival(page)).toHaveCount(0);

    // Noted on the frame after it went.
    await expect.poll(gone).not.toBeNull();
    const at = await gone();
    // 1000 for the files, 500 to lift, and a slow machine's share.
    expect(at! - ready).toBeLessThan(2500);
    await expect(page.getByRole('heading', { level: 1 })).toBeInViewport();
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('with the scripts failing, or slow, it goes by itself', async ({
    page,
}) => {
    test.slow();

    for (const motion of ['no-preference', 'reduce'] as const) {
        await page.emulateMedia({ reducedMotion: motion });
        await page.route(/\/build\/assets\/.*\.js/, (route) => route.abort());
        await page.goto('/');
        await expect(arrival(page)).toBeVisible();
        // A press goes through it all the while.
        expect(
            await arrival(page).evaluate(
                (element) => getComputedStyle(element).pointerEvents,
            ),
        ).toBe('none');
        await expect(arrival(page)).toBeHidden({ timeout: 10_000 });
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('the pebbles are there only when it takes a moment, and are still where motion is not wanted', async ({
    page,
}) => {
    const stone = page.locator('.arrival__stone').first();
    const ink = () =>
        stone.evaluate((element) => Number(getComputedStyle(element).opacity));
    let release: () => void = () => undefined;
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });

    await page.route(/\/build\/assets\/app-.*\.js/, async (route) => {
        await held;
        await route.continue();
    });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto('/', { waitUntil: 'commit' });
    await expect.poll(ink).toBeGreaterThan(0.2);
    expect(
        await page
            .locator('.arrival__ripple')
            .evaluateAll((ripples) =>
                ripples.map((ripple) => getComputedStyle(ripple).opacity),
            ),
    ).toEqual(['0', '0']);
    release();
    await expect(arrival(page)).toHaveCount(0);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
});

test('without scripts there is nothing over the page', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();

    await page.goto('/');
    await expect(page.locator('.arrival')).toBeHidden();
    await context.close();
});
