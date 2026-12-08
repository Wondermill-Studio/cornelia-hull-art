import { expect } from '@playwright/test';
import type { APIRequestContext, Page } from '@playwright/test';

/**
 * For the public pages' tests: what a visitor is left with after pages
 * have changed (resources/js/motion), and which built files hold the
 * animation code.
 */

export type PageState = {
    path: string;
    /** The pages in <main>: component, leaving or not, pinned or not. */
    frames: { identity: string; leaving: boolean; fixed: boolean }[];
    mains: number;
    headings: number;
    /** Opacity of the page's heading, through everything around it. */
    opacity: number;
    inert: number;
    hidden: number;
    /** Whether the pointer reaches the heading. */
    pointer: boolean;
    title: string;
};

export function pageState(page: Page): Promise<PageState> {
    return page.evaluate(() => {
        const heading = document.querySelector('main h1');
        let opacity = heading ? 1 : 0;
        let pointer = true;

        for (let e: Element | null = heading; e; e = e.parentElement) {
            const style = getComputedStyle(e);
            opacity *= Number(style.opacity);
            pointer &&= style.pointerEvents !== 'none';
        }

        return {
            path: location.pathname,
            frames: Array.from(
                document.querySelectorAll<HTMLElement>('[data-page-frame]'),
                (frame) => ({
                    identity: frame.dataset.pageFrame ?? '',
                    leaving: 'leaving' in frame.dataset,
                    fixed: getComputedStyle(frame).position === 'fixed',
                }),
            ),
            mains: document.querySelectorAll('main').length,
            headings: document.querySelectorAll('h1').length,
            opacity,
            inert: document.querySelectorAll('main [inert], main[inert]')
                .length,
            hidden: document.querySelectorAll(
                'main [data-page-frame][aria-hidden="true"]',
            ).length,
            pointer,
            title: document.title,
        };
    });
}

/** The page component that belongs to an address of the sample site. */
export function componentFor(path: string): string {
    if (path === '/') {
        return 'site/home';
    }
    if (path === '/gallery') {
        return 'site/gallery';
    }
    if (path === '/contact') {
        return 'site/contact';
    }
    if (path.startsWith('/artwork/')) {
        return 'site/artwork';
    }
    if (path === '/commissions') {
        return 'site/commissions';
    }
    if (path.startsWith('/request/')) {
        return 'site/request';
    }
    if (path.startsWith('/quote/')) {
        return 'site/quote';
    }
    if (/^\/made-to-order\/[^/]+\/request$/.test(path)) {
        return 'site/series-request';
    }
    if (path === '/made-to-order') {
        return 'site/made-to-order';
    }
    if (path.startsWith('/made-to-order/')) {
        return 'site/series';
    }
    if (path === '/cart') {
        return 'site/cart';
    }
    if (path.startsWith('/order/')) {
        return 'site/order';
    }
    if (path.startsWith('/fake-gateway/')) {
        return 'site/fake-gateway';
    }

    return 'site/page';
}

/**
 * Waits until exactly one page is in <main>, the one of the address:
 * fully there, in the document's flow, within reach of pointer, keyboard
 * and screen reader, with nothing of another page left behind.
 */
export async function whole(page: Page): Promise<PageState> {
    let last: PageState | null = null;

    await expect
        .poll(
            async () => {
                last = await pageState(page);

                return {
                    // Against the address at this same moment: a visit
                    // still on its way may yet change both.
                    matches:
                        last.frames[0]?.identity === componentFor(last.path),
                    frames: last.frames.map(({ leaving, fixed }) => ({
                        leaving,
                        fixed,
                    })),
                    mains: last.mains,
                    headings: last.headings,
                    opacity: last.opacity,
                    inert: last.inert,
                    hidden: last.hidden,
                    pointer: last.pointer,
                };
            },
            { timeout: 15_000 },
        )
        .toEqual({
            matches: true,
            frames: [{ leaving: false, fixed: false }],
            mains: 1,
            headings: 1,
            opacity: 1,
            inert: 0,
            hidden: 0,
            pointer: true,
        });

    return last as unknown as PageState;
}

/**
 * Presses "More pieces" in the gallery. Bringing the link into the window,
 * as a press does, starts the next batch by itself; when that batch is
 * there before the press lands, the link has moved under it, or is gone
 * with the last batch, and the press waits for ever (seen now and then in
 * Chromium, and more often in WebKit, which is slower to press). So the
 * batch's answer is held until the press has landed.
 */
export async function pressMorePieces(page: Page): Promise<void> {
    let release = () => {};
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });

    await page.route(/\/gallery\?(.*&)?page=\d+$/, async (route) => {
        await held;
        await route.continue();
    });

    try {
        // Its words change while a batch is on its way.
        await page
            .getByRole('link', { name: /^(More pieces|Loading more pieces…)$/ })
            .click();
    } finally {
        release();
    }
}

type Manifest = Record<string, { file: string; imports?: string[] }>;

function closure(manifest: Manifest, key: string, seen = new Set<string>()) {
    for (const next of manifest[key]?.imports ?? []) {
        if (!seen.has(next)) {
            seen.add(next);
            closure(manifest, next, seen);
        }
    }

    return seen;
}

/**
 * The built files of the animation code, read from the build's manifest
 * rather than guessed from file names: `lazy` is the file public pages
 * ask for after they are on the screen (resources/js/motion/features.ts);
 * `all` adds every file it needs that the application's entry does not
 * (so: every file that holds part of Motion).
 */
export async function animationFiles(
    request: APIRequestContext,
): Promise<{ lazy: string; all: string[] }> {
    const manifest = (await (
        await request.get('/build/manifest.json')
    ).json()) as Manifest;
    const features = 'resources/js/motion/features.ts';
    const entry = 'resources/js/app.tsx';
    const shared = closure(manifest, entry).add(entry);

    return {
        lazy: `/build/${manifest[features].file}`,
        all: [features, ...closure(manifest, features)]
            .filter((key) => !shared.has(key))
            .map((key) => `/build/${manifest[key].file}`),
    };
}
