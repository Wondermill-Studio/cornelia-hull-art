import type { Page, TestInfo } from '@playwright/test';
import { expect } from '@playwright/test';
import { signedInAs, test } from './auth';
import { settle, themed, themes, watchForProblems } from './support';

/**
 * Each page downloads each of its fonts once, as WOFF2, from this site, and
 * what it preloads is the file its stylesheet draws that face with.
 *
 * The font plugin once wrote two @font-face rules per face, WOFF2 then WOFF,
 * with the same descriptors; the later one wins, so a page preloaded the
 * WOFF2 and then downloaded and used the WOFF as well (vite.config.ts,
 * woff2Only).
 *
 * A theme preloads all its upright weights, and a page need not draw with
 * every one of them (the sign-in page has no 600 weight). Such a preload is
 * reported as an annotation, "unused preload", not failed: which weights to
 * preload is a separate choice.
 */

type FontUse = {
    /** Every font address asked for, in order, repeats included. */
    requested: string[];
    /** Addresses of <link rel="preload" as="font">. */
    preloaded: string[];
    /** Addresses in the src of every @font-face rule on the page. */
    declared: string[];
    /** Addresses of the faces the page has loaded and so can draw with. */
    used: string[];
    /** Faces declared by more than one @font-face rule. */
    duplicateFaces: string[];
    /** Every host the page asked anything of. */
    hosts: string[];
};

async function fontsOf(page: Page, path: string): Promise<FontUse> {
    const requested: string[] = [];
    const hosts = new Set<string>();

    page.on('request', (request) => {
        hosts.add(new URL(request.url()).host);

        if (request.resourceType() === 'font') {
            requested.push(new URL(request.url()).pathname);
        }
    });

    await page.goto(path);
    await settle(page);

    const { preloaded, declared, used, duplicateFaces } = await page.evaluate(
        () => {
            const pathOf = (url: string) =>
                new URL(url, location.href).pathname;
            const preloads = Array.from(
                document.querySelectorAll<HTMLLinkElement>(
                    'link[rel="preload"][as="font"]',
                ),
                (link) => pathOf(link.href),
            );

            // A face is used when the browser has loaded it. Which file it came
            // from is its rule's src; with one rule per face that is unambiguous.
            const loaded = new Set(
                Array.from(document.fonts)
                    .filter((face) => face.status === 'loaded')
                    .map(
                        (face) =>
                            `${face.family.replace(/"/g, '')}|${face.weight}|${face.style}`,
                    ),
            );
            const all: string[] = [];
            const drawn: string[] = [];
            const faces: string[] = [];

            for (const sheet of Array.from(document.styleSheets)) {
                for (const rule of Array.from(sheet.cssRules)) {
                    if (!(rule instanceof CSSFontFaceRule)) {
                        continue;
                    }

                    const style = rule.style;
                    const key = `${style.getPropertyValue('font-family').replace(/"/g, '')}|${style.getPropertyValue('font-weight')}|${style.getPropertyValue('font-style')}`;
                    const files = Array.from(
                        style
                            .getPropertyValue('src')
                            .matchAll(/url\("?([^")]+)"?\)/g),
                        (match) => pathOf(match[1]),
                    );

                    faces.push(
                        `${key}|${style.getPropertyValue('unicode-range')}`,
                    );
                    all.push(...files);

                    if (loaded.has(key)) {
                        drawn.push(...files);
                    }
                }
            }

            return {
                preloaded: preloads,
                declared: all,
                used: drawn,
                duplicateFaces: faces.filter(
                    (face, index) => faces.indexOf(face) !== index,
                ),
            };
        },
    );

    return {
        requested,
        preloaded,
        declared,
        used,
        duplicateFaces,
        hosts: [...hosts],
    };
}

function expectOneWoff2DownloadEach(fonts: FontUse, testInfo: TestInfo): void {
    expect(fonts.requested.length, 'the page uses fonts').toBeGreaterThan(0);

    expect(fonts.duplicateFaces, 'one @font-face rule per face').toEqual([]);

    for (const file of fonts.requested) {
        expect(file, 'fonts are WOFF2').toMatch(/\.woff2$/);
    }

    expect(
        fonts.requested.filter(
            (file, index) => fonts.requested.indexOf(file) !== index,
        ),
        'no font is downloaded twice',
    ).toEqual([]);

    for (const file of fonts.requested) {
        expect(fonts.declared, `${file} is in an @font-face rule`).toContain(
            file,
        );
    }

    for (const file of fonts.preloaded) {
        expect(
            fonts.declared,
            `the preloaded ${file} is what the stylesheet uses`,
        ).toContain(file);

        if (!fonts.used.includes(file)) {
            testInfo.annotations.push({
                type: 'unused preload',
                description: file,
            });
        }
    }

    expect(fonts.hosts, 'nothing is asked of another site').toEqual([
        'localhost:8100',
    ]);
}

test.describe('fonts', () => {
    test.beforeEach(({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'desktop',
            'one viewport is enough',
        );
    });

    for (const theme of themes) {
        test(`the sample home page in ${theme} downloads each font once and preloads only WOFF2 files its styles use`, async ({
            page,
        }, testInfo) => {
            const problems = watchForProblems(page);
            const fonts = await fontsOf(
                page,
                themed('/styleguide/home', theme),
            );

            expectOneWoff2DownloadEach(fonts, testInfo);
            expect(problems).toEqual([]);
        });
    }

    test('the sign-in page downloads each font once and preloads only WOFF2 files its styles use', async ({
        page,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const fonts = await fontsOf(page, '/login');

        expectOneWoff2DownloadEach(fonts, testInfo);
        expect(problems).toEqual([]);
    });

    test.describe('in the studio', () => {
        test.use({ storageState: signedInAs('editor') });

        test('a studio page downloads each font once and preloads only WOFF2 files its styles use', async ({
            page,
        }, testInfo) => {
            const problems = watchForProblems(page);
            const fonts = await fontsOf(page, '/studio');

            await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
            expectOneWoff2DownloadEach(fonts, testInfo);
            expect(problems).toEqual([]);
        });
    });
});
