import { expect, test } from '@playwright/test';
import { settle } from './support';

// The time the whole page takes to fade from one look to the next when a
// visitor changes the theme (the browser's View Transition API). It is a
// motion token, `--motion-duration-theme` (docs/motion.md); this reads
// what the browser actually runs, so that naming the value changed
// nothing (the design audit's AU-59).
test('the fade between looks runs for the time its token says: 320 ms', async ({
    page,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'one viewport is enough');

    await page.goto('/styleguide/home');
    await settle(page);

    const fade = await page.evaluate(async () => {
        const root = document.documentElement;
        const token = getComputedStyle(root)
            .getPropertyValue('--motion-duration-theme')
            .trim();

        // As lib/site-theme.ts does it: the mark on <html>, then the
        // browser's transition round the change.
        root.setAttribute('data-theme-transition', '');

        const transition = document.startViewTransition(() => {});
        await transition.ready;

        const running = document
            .getAnimations()
            .map((animation) => ({
                part:
                    (animation.effect as KeyframeEffect | null)
                        ?.pseudoElement ?? '',
                duration: animation.effect?.getComputedTiming().duration,
            }))
            .filter(({ part }) =>
                /^::view-transition-(old|new)\(root\)$/.test(part),
            );

        transition.skipTransition();
        root.removeAttribute('data-theme-transition');

        return { token, running };
    });

    // As the build writes it: "320ms", or the same time as ".32s".
    expect(fade.token).toMatch(/^(320ms|0?\.32s)$/);
    // The old page and the new one, each with the browser's own
    // animations (a fade, and how the two are mixed): every one of them
    // runs for the token's time.
    expect([...new Set(fade.running.map(({ part }) => part))].sort()).toEqual([
        '::view-transition-new(root)',
        '::view-transition-old(root)',
    ]);

    for (const { part, duration } of fade.running) {
        expect(duration, part).toBe(320);
    }
});
