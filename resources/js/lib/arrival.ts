/*
 * The end of a public page's arrival (resources/views/arrival.blade.php):
 * the theme's background with a few pebbles, over a page that is being put
 * together for the first time. It lifts when what a visitor sees first is
 * there to be seen: the page drawn, its typefaces in, and the scenery at
 * its head, if it has any, ready to paint. Nothing further down is waited
 * for, and there is no least time.
 */

/**
 * How long after the page is drawn it may stay for a typeface or the
 * scenery, in milliseconds. A page with neither is whole and readable, so
 * a slow or failed file costs this much and no more.
 */
const ENOUGH = 1000;
/** A little over the lifting's own 420 ms, after which it is taken away. */
const LIFTED = 500;

let ended = false;

function after(ms: number): Promise<void> {
    return new Promise((resolve) => {
        window.setTimeout(resolve, ms);
    });
}

/** The scenery at the head of the page, decoded, or failed. */
async function scenery(): Promise<void> {
    const painting = document.querySelector<HTMLImageElement>(
        '.scenery-stage--hero .scenery-stage__img',
    );

    await painting?.decode().catch(() => undefined);
}

async function typefaces(): Promise<void> {
    // Laying the page out is what makes the browser ask for them.
    document.body.getBoundingClientRect();
    await document.fonts.ready;
}

/**
 * Lift it, once for a document. Called when a page is on the screen, or
 * whatever stands in for one that failed.
 */
export function endArrival(): void {
    if (ended || typeof document === 'undefined') {
        return;
    }

    ended = true;

    const arrival = document.querySelector<HTMLElement>('[data-arrival]');

    if (!arrival) {
        return;
    }

    void Promise.race([
        Promise.allSettled([typefaces(), scenery()]),
        after(ENOUGH),
    ]).then(async () => {
        arrival.dataset.lifting = '';
        // By the clock, not by `transitionend`: there is none under
        // reduced motion or in a hidden tab.
        await after(LIFTED);
        arrival.remove();
    });
}
