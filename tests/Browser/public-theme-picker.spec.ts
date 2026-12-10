import { expect, test } from '@playwright/test';
import { settle, themes, watchForProblems } from './support';

/**
 * Public-facing zero-reload theme picker in the footer, home-logo cycling
 * (D-210, D-211, D-212), and the refined desktop navigation indicators.
 */

test.describe('public theme picker, home-logo cycling, and refined nav', () => {
    test.beforeEach(({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'behavioural check; layout and focus are verified on all viewports by site-home and public-a11y',
        );
    });

    test('footer dot picker switches themes in place without reloading or losing scroll and persists across pages', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/');
        await settle(page);

        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'morning-mist',
        );

        const footer = page.getByRole('contentinfo');
        const nav = footer.getByRole('navigation', { name: 'Footer' });
        const picker = footer.getByRole('group', { name: 'Site theme' });
        await footer.scrollIntoViewIfNeeded();
        await expect(picker).toBeVisible();

        const buttons = picker.getByRole('button');
        await expect(buttons).toHaveCount(themes.length);
        await expect(
            picker.getByRole('button', { name: 'Morning Mist & Spruce' }),
        ).toHaveAttribute('aria-pressed', 'true');

        // Positioned on the right end of the footer links row on desktop.
        const navBox = await nav.boundingBox();
        const pickerBox = await picker.boundingBox();
        expect(navBox).not.toBeNull();
        expect(pickerBox).not.toBeNull();
        expect(pickerBox!.x).toBeGreaterThan(navBox!.x + navBox!.width - 1);

        // Mark this document instance and capture scroll + max scroll before switching.
        const beforeSwitch = await page.evaluate(() => {
            (window as unknown as { __sameDoc: boolean }).__sameDoc = true;

            return {
                scrollY: window.scrollY,
                maxScroll:
                    document.documentElement.scrollHeight - window.innerHeight,
            };
        });
        expect(beforeSwitch.scrollY).toBeGreaterThan(200);

        // Pick Blue Hour & Deep Pines from the footer pill: switches smoothly in place.
        await picker
            .getByRole('button', { name: 'Blue Hour & Deep Pines' })
            .click();

        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );
        await expect(page.locator('html')).toHaveAttribute(
            'data-scheme',
            'dark',
        );
        await expect(
            picker.getByRole('button', { name: 'Blue Hour & Deep Pines' }),
        ).toHaveAttribute('aria-pressed', 'true');
        await expect(page.locator('main h1')).toHaveText(
            'Where the evening light lingers',
        );

        // Zero page reload and scroll stays anchored at the footer (accounting
        // only for small document-height deltas between theme font metrics).
        const afterSwitch = await page.evaluate(() => ({
            sameDoc: (window as unknown as { __sameDoc?: boolean }).__sameDoc,
            scrollY: window.scrollY,
            maxScroll:
                document.documentElement.scrollHeight - window.innerHeight,
        }));
        expect(afterSwitch.sameDoc).toBe(true);
        expect(
            Math.abs(
                afterSwitch.scrollY -
                    Math.min(beforeSwitch.scrollY, afterSwitch.maxScroll),
            ),
        ).toBeLessThanOrEqual(4);
        await expect(picker).toBeInViewport();

        // Navigating to Gallery keeps the SPA session (no 409 reload) and theme.
        await page.evaluate(() => window.scrollTo(0, 0));
        await page
            .getByRole('banner')
            .getByRole('link', { name: 'Gallery' })
            .click();
        await expect(page).toHaveURL(/\/gallery$/);
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );
        expect(
            await page.evaluate(
                () => (window as unknown as { __sameDoc?: boolean }).__sameDoc,
            ),
        ).toBe(true);

        // A full browser reload renders Blue Hour directly from the server cookie.
        await page.reload();
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );

        // Visit a content page (/contact) and switch theme in place from its quiet shoreline footer.
        await page.goto('/contact');
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );
        await expect(footer).toHaveAttribute('data-scenery', 'quiet');

        await footer.scrollIntoViewIfNeeded();
        const contactBefore = await page.evaluate(() => {
            (window as unknown as { __sameDoc: boolean }).__sameDoc = true;

            return {
                scrollY: window.scrollY,
                maxScroll:
                    document.documentElement.scrollHeight - window.innerHeight,
            };
        });

        await picker
            .getByRole('button', { name: 'Rose Dawn Over the Peaks' })
            .click();
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'rose-dawn',
        );
        await expect(page).toHaveURL(/\/contact$/);
        const contactAfter = await page.evaluate(() => ({
            sameDoc: (window as unknown as { __sameDoc?: boolean }).__sameDoc,
            scrollY: window.scrollY,
            maxScroll:
                document.documentElement.scrollHeight - window.innerHeight,
        }));
        expect(contactAfter.sameDoc).toBe(true);
        expect(
            Math.abs(
                contactAfter.scrollY -
                    Math.min(contactBefore.scrollY, contactAfter.maxScroll),
            ),
        ).toBeLessThanOrEqual(4);
        await expect(picker).toBeInViewport();

        expect(problems).toEqual([]);
    });

    test('clicking the Cornelia Hull logo goes home first, disables cleanly with an arrow cursor after each switch, then re-enables with a pointer cursor', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        // Start on Gallery: the logo is always an enabled link with a pointer cursor.
        await page.goto('/gallery');
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'morning-mist',
        );

        const brandLink = () =>
            page
                .getByRole('banner')
                .getByRole('link', { name: 'Cornelia Hull' });
        const brandButton = () =>
            page
                .getByRole('banner')
                .getByRole('button', { name: 'Cornelia Hull' });

        await expect(brandLink()).toBeVisible();
        await expect(brandLink()).toHaveCSS('cursor', 'pointer');

        // First click from another page navigates to Home without cycling.
        await brandLink().click();
        await expect(page).toHaveURL(/\/$/);
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'morning-mist',
        );

        // On Home: the logo becomes an enabled button with a pointer cursor ready to switch themes.
        await expect(brandButton()).toBeEnabled();
        await expect(brandButton()).toHaveCSS('cursor', 'pointer');

        await page.evaluate(() => {
            (window as unknown as { __sameDoc: boolean }).__sameDoc = true;
        });

        // Click to cycle to birch-shore in place: immediately disabled with arrow cursor, no reload.
        await brandButton().click();
        await expect(brandButton()).toBeDisabled();
        await expect(brandButton()).toHaveCSS('cursor', 'default');
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'birch-shore',
        );
        await expect(page.locator('main h1')).toHaveText(
            'Quiet water, painted on stone',
        );
        expect(
            await page.evaluate(
                () => (window as unknown as { __sameDoc?: boolean }).__sameDoc,
            ),
        ).toBe(true);

        // Even while the Home logo cooldown is active, navigating to another page
        // makes the logo an immediately clickable Home link with a pointer cursor.
        await page
            .getByRole('banner')
            .getByRole('link', { name: 'Gallery' })
            .click();
        await expect(page).toHaveURL(/\/gallery$/);
        await expect(brandLink()).toBeVisible();
        await expect(brandLink()).toHaveCSS('cursor', 'pointer');

        await brandLink().click();
        await expect(page).toHaveURL(/\/$/);

        // Once the cooldown elapses on Home, the button reactivates with a pointer cursor.
        await expect(brandButton()).toBeEnabled({ timeout: 3000 });
        await expect(brandButton()).toHaveCSS('cursor', 'pointer');

        // Next click advances in place to rose-dawn, and again disables briefly.
        await brandButton().click();
        await expect(brandButton()).toBeDisabled();
        await expect(brandButton()).toHaveCSS('cursor', 'default');
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'rose-dawn',
        );
        await expect(brandButton()).toBeEnabled({ timeout: 3000 });
        await expect(brandButton()).toHaveCSS('cursor', 'pointer');

        // Wrap around from the last theme (blue-hour) back to morning-mist.
        await page.context().addCookies([
            {
                name: 'site_theme',
                value: 'blue-hour',
                url: page.url(),
            },
        ]);
        await page.reload();
        await settle(page);
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );
        await expect(brandButton()).toBeEnabled();

        await brandButton().click();
        await expect(brandButton()).toBeDisabled();
        await expect(brandButton()).toHaveCSS('cursor', 'default');
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'morning-mist',
        );
        await expect(brandButton()).toBeEnabled({ timeout: 3000 });
        await expect(brandButton()).toHaveCSS('cursor', 'pointer');

        expect(problems).toEqual([]);
    });

    test('navigating between gallery and home never draws two hero scenery layers at once', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/gallery');
        await settle(page);

        const watchOverlap = () =>
            page.evaluate(() => {
                const state = { maxVisible: 0, running: true };
                (
                    window as unknown as { __sceneryCheck: typeof state }
                ).__sceneryCheck = state;

                const sample = () => {
                    const visible = Array.from(
                        document.querySelectorAll<HTMLElement>(
                            'main .scenery-stage',
                        ),
                    ).filter((stage) => {
                        for (
                            let el: HTMLElement | null = stage;
                            el;
                            el = el.parentElement
                        ) {
                            const style = getComputedStyle(el);

                            if (
                                style.display === 'none' ||
                                style.visibility === 'hidden' ||
                                Number(style.opacity) === 0
                            ) {
                                return false;
                            }
                        }

                        return true;
                    }).length;

                    if (visible > state.maxVisible) {
                        state.maxVisible = visible;
                    }
                };

                const observer = new MutationObserver(sample);
                observer.observe(document.body, {
                    subtree: true,
                    childList: true,
                    attributes: true,
                });

                const tick = () => {
                    sample();

                    if (state.running) {
                        requestAnimationFrame(tick);
                    } else {
                        observer.disconnect();
                    }
                };

                sample();
                requestAnimationFrame(tick);
            });

        const finishWatch = () =>
            page.evaluate(() => {
                const state = (
                    window as unknown as {
                        __sceneryCheck: {
                            maxVisible: number;
                            running: boolean;
                        };
                    }
                ).__sceneryCheck;
                state.running = false;

                return state.maxVisible;
            });

        // Gallery (top) -> Home via header logo
        await watchOverlap();
        await page
            .getByRole('banner')
            .getByRole('link', { name: 'Cornelia Hull' })
            .click();
        await expect(page).toHaveURL(/\/$/);
        await page.waitForTimeout(800);
        expect(await finishWatch()).toBe(1);

        // Home -> Gallery via Enter the gallery
        await watchOverlap();
        await page.getByRole('link', { name: 'Enter the gallery' }).click();
        await expect(page).toHaveURL(/\/gallery$/);
        await page.waitForTimeout(800);
        expect(await finishWatch()).toBe(1);

        // Gallery (scrolled down) -> Home via browser Back
        await page.evaluate(() => window.scrollTo(0, 600));
        await page.waitForTimeout(150);
        await watchOverlap();
        await page.goBack();
        await expect(page).toHaveURL(/\/$/);
        await page.waitForTimeout(800);
        expect(await finishWatch()).toBe(1);

        expect(problems).toEqual([]);
    });

    test('desktop nav moves its active glow with a bloom on navigation and slides the hover/focus underline', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/');
        await settle(page);

        const nav = page
            .getByRole('banner')
            .getByRole('navigation', { name: 'Main' });
        const aura = nav.locator('[data-nav-active-aura]');
        const rail = nav.locator('[data-nav-hover-rail]');
        const homeLink = nav.getByRole('link', { name: 'Home' });
        const galleryLink = nav.getByRole('link', { name: 'Gallery' });
        const contactLink = nav.getByRole('link', { name: 'Contact' });

        // Active glow starts calmly on Home with no arrival bloom on first load.
        await expect(aura).toHaveAttribute('data-nav-bloom', '0');
        await expect(rail).toHaveAttribute('data-visible', 'false');

        const homeBox = await homeLink.boundingBox();
        const galleryBox = await galleryLink.boundingBox();
        const contactBox = await contactLink.boundingBox();
        const auraHomeBox = await aura.boundingBox();
        expect(homeBox).not.toBeNull();
        expect(galleryBox).not.toBeNull();
        expect(contactBox).not.toBeNull();
        expect(auraHomeBox).not.toBeNull();
        expect(auraHomeBox!.x).toBeLessThan(homeBox!.x);
        expect(auraHomeBox!.x + auraHomeBox!.width).toBeGreaterThan(
            homeBox!.x + homeBox!.width,
        );

        // Hover Gallery -> charcoal underline appears directly beneath Gallery; move to Contact -> glides right.
        await galleryLink.hover();
        await expect(rail).toHaveAttribute('data-visible', 'true');
        await expect
            .poll(async () => Math.round((await rail.boundingBox())?.x ?? -1))
            .toBeCloseTo(Math.round(galleryBox!.x - 3), -1);

        await contactLink.hover();
        await expect
            .poll(async () => Math.round((await rail.boundingBox())?.x ?? -1))
            .toBeCloseTo(Math.round(contactBox!.x - 3), -1);

        // Keyboard focus moves the charcoal underline rail with NO focus outline box.
        await galleryLink.focus();
        await expect(rail).toHaveAttribute('data-visible', 'true');
        await expect(galleryLink).toHaveCSS('outline-style', 'none');
        await expect
            .poll(async () => Math.round((await rail.boundingBox())?.x ?? -1))
            .toBeCloseTo(Math.round(galleryBox!.x - 3), -1);

        // Clicking Gallery moves the active glow to Gallery and triggers the arrival bloom.
        await galleryLink.click();
        await expect(page).toHaveURL(/\/gallery$/);
        await expect(galleryLink).toHaveAttribute('aria-current', 'page');
        await expect(aura).toHaveAttribute('data-nav-bloom', '1');
        await expect
            .poll(async () => {
                const box = await aura.boundingBox();

                return box ? box.x + box.width / 2 : -1;
            })
            .toBeCloseTo(galleryBox!.x + galleryBox!.width / 2, -1);

        expect(problems).toEqual([]);
    });

    test('artist signature logo tracks each theme ink colour and applies contour glow only on overlay headers', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/');
        await settle(page);

        const inspectBrand = () =>
            page.evaluate(() => {
                const glyph = document.querySelector<HTMLElement>(
                    'header [data-brand-signature]',
                );
                const wrap = glyph?.parentElement as HTMLElement | null;
                const scope =
                    document.querySelector<HTMLElement>('#app [data-theme]') ??
                    document.documentElement;
                if (!glyph || !wrap) {
                    return null;
                }
                const rect = glyph.getBoundingClientRect();
                const glyphStyle = getComputedStyle(glyph);
                const wrapStyle = getComputedStyle(wrap);
                const scopeStyle = getComputedStyle(scope);

                return {
                    width: rect.width,
                    height: rect.height,
                    ratio: rect.width / rect.height,
                    ink: glyphStyle.backgroundColor,
                    foreground: scopeStyle.color,
                    maskImage:
                        glyphStyle.maskImage || glyphStyle.webkitMaskImage,
                    filter: wrapStyle.filter,
                };
            });

        const morning = await inspectBrand();
        expect(morning).not.toBeNull();
        expect(morning!.height).toBeGreaterThanOrEqual(48);
        expect(morning!.ratio).toBeCloseTo(1024 / 465, 1);
        expect(morning!.ink).toBe(morning!.foreground);
        expect(morning!.maskImage).toContain('cornelia-signature');
        expect(morning!.filter).toContain('drop-shadow(');

        // Switch in place to dark Blue Hour via the footer picker: ink flips to warm ivory and glow updates.
        const footer = page.getByRole('contentinfo');
        await footer.scrollIntoViewIfNeeded();
        await footer
            .getByRole('button', { name: 'Blue Hour & Deep Pines' })
            .click();
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );

        const blueHour = await inspectBrand();
        expect(blueHour).not.toBeNull();
        expect(blueHour!.ink).toBe(blueHour!.foreground);
        expect(blueHour!.ink).not.toBe(morning!.ink);
        expect(blueHour!.filter).toContain('drop-shadow(');
        expect(blueHour!.filter).not.toBe(morning!.filter);

        // On a solid content-page header (/contact), signature keeps theme ink with no scenery glow.
        await page.goto('/contact');
        await settle(page);
        const contact = await inspectBrand();
        expect(contact).not.toBeNull();
        expect(contact!.ink).toBe(contact!.foreground);
        expect(contact!.filter).toBe('none');

        expect(problems).toEqual([]);
    });
});
