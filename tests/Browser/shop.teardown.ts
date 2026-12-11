import { expect } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { newSignedInContext, test as teardown } from './auth';
import { whole } from './public-support';
import {
    animals,
    closeShop,
    expectNoSidewaysScroll,
    openShop,
} from './shop-support';
import { settle, themed, themes, watchForProblems } from './support';

/**
 * Closes the shop again once its tests are done (project shop-closed),
 * and looks at made to order with the shop off: the series are still
 * shown, with their styles and photographs, and there is no price, no
 * note and no way to buy. (Here, because a series on the site adds "Made
 * to order" to every page's menu, which the tests of the site without a
 * shop, run before, do not expect.)
 *
 * Then, last of all, "Offer made to order" is switched off and on again
 * in Site settings (D-242). Off takes every series off the site, which
 * the tests of the shop do not expect either; nothing else is running by
 * now. One after the other: both read the same site.
 */
teardown.describe.configure({ mode: 'serial' });

teardown('close the shop', async ({ request, page }) => {
    teardown.setTimeout(120_000);
    await openShop(request);
    const series = await animals(request, 'Shop Off Animals');
    await closeShop(request);
    // The Contact page, which a series' page leads to while the shop is
    // off. On already in a whole run (public.setup.ts), where asking
    // again changes nothing; asked so that this can be run alone.
    expect((await request.post('/e2e/fixtures/contact')).ok()).toBe(true);

    const problems = watchForProblems(page);

    await page.goto('/made-to-order');
    await settle(page);
    await whole(page);
    const card = page
        .locator('[data-test="series-card"]')
        .filter({ hasText: series.title });
    await expect(card).toBeVisible();
    await expect(page.locator('main')).not.toContainText('$');
    await expect(page.locator('a[href="/cart"]')).toHaveCount(0);

    for (const theme of themes) {
        await page.goto(themed(`/made-to-order/${series.slug}`, theme));
        await settle(page);
        await whole(page);
        await expect(
            page.getByRole('heading', { level: 1, name: series.title }),
        ).toBeVisible();
        await expect(page.locator('main article')).not.toContainText('$');
        await expect(page.locator('[data-test="series-price"]')).toHaveCount(0);
        await expect(
            page.locator('[data-test="series-order-form"]'),
        ).toHaveCount(0);
        await expect(page.getByRole('button', { name: /to cart/ })).toHaveCount(
            0,
        );
        await expect(page.getByRole('textbox')).toHaveCount(0);
        await expect(page.locator('a[href="/cart"]')).toHaveCount(0);
        // How long making one takes is still said; that it is "made after
        // you order" is not, since nothing can be ordered.
        await expect(page.locator('main article')).toContainText(
            'About three weeks',
        );
        await expect(page.locator('main article')).not.toContainText(
            'after you order',
        );
        // Nothing follows from choosing a style here, so the page does
        // not ask her to choose one: the styles are shown, and the one
        // thing she can do is ask (design audit AU-53).
        await expect(
            page
                .getByRole('navigation', { name: 'Styles' })
                .getByRole('heading', { name: 'Styles', exact: true }),
        ).toBeVisible();
        await expect(page.locator('main article')).not.toContainText(
            'Choose a style',
        );
        await expect(
            page.getByRole('link', { name: 'Ask about this series' }),
        ).toHaveAttribute('href', '/contact');
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);
    }

    // The styles still put their photographs first. (From the page as a
    // visitor has it: a link out of a page opened with `?theme=` changes
    // the theme, which the site answers with a whole new page.)
    await page.goto(`/made-to-order/${series.slug}`);
    await settle(page);
    await whole(page);
    await page
        .getByRole('navigation', { name: 'Styles' })
        .getByRole('link', { name: 'Sheep' })
        .click();
    await expect(page).toHaveURL(/\?style=sheep/);
    await expect(page.locator('main figure img').first()).toHaveAttribute(
        'alt',
        /sheep alone$/,
    );
    await expect(page.locator('main article')).not.toContainText('$');

    expect(problems).toEqual([]);
});

teardown(
    'made to order is switched off and on again in Site settings, and the site follows',
    async ({ browser, request, page }) => {
        teardown.setTimeout(120_000);
        const series = await animals(request, 'Switched Off Animals');
        const address = `/made-to-order/${series.slug}`;
        // Asked for on purpose while it is off: both are "not found".
        const problems = watchForProblems(page, {
            expected: [
                { status: 404, path: '/made-to-order' },
                { status: 404, path: address },
            ],
            // The test leaves each page as soon as it has settled. Seen on
            // 11 December 2026 when the whole suite ran: the home page asked
            // for its larger picture 39 ms after the visit to /made-to-order
            // had begun, and the browser cancelled it. As in watchShop(), a
            // picture cancelled by a page load begun after it was asked for
            // is the page being left; any other cancelled picture counts.
            leftBehind: ['font', 'image'],
        });

        const studio = await newSignedInContext(browser, 'owner');
        const owner = await studio.newPage();
        const studioProblems = watchForProblems(owner);
        const choice = owner.getByRole('group', {
            name: 'Offer made to order',
        });
        const save = owner.getByRole('button', {
            name: 'Save changes',
            exact: true,
        });
        const saved = owner.locator('[data-slot="save-state"]');
        const notice = owner.locator('[data-test="made-to-order-off"]');

        /** Chooses Off or On in Site settings and saves, as she would. */
        const offer = async (answer: 'Off' | 'On') => {
            await owner.goto('/studio/site-settings');
            await settle(owner);
            await choice
                .locator('label')
                .filter({ hasText: new RegExp(`^${answer}$`) })
                .click();
            await expect(saved).toContainText('Not saved yet');
            await save.click();
            await expect(saved).toContainText(/Saved\s+at \d/);
            // Kept: the screen opened again shows what was saved.
            await owner.reload();
            await settle(owner);
            await expect(
                choice.getByRole('radio', { name: answer, exact: true }),
            ).toBeChecked();
        };

        /** The links to the list anywhere on a page: its menu and its footer. */
        const toTheList = page.locator('a[href="/made-to-order"]');

        try {
            // On, as it is until she says otherwise: the switch says so, with
            // what it does, and the site has the list in its footer and menu.
            await owner.goto('/studio/site-settings');
            await settle(owner);
            await expect(
                choice.getByRole('radio', { name: 'On', exact: true }),
            ).toBeChecked();
            await expect(choice).toContainText(
                'nothing is being made to order just now',
            );
            await expect(choice).toContainText(
                'orders and quotes you already have are not changed',
            );
            await owner.goto('/studio/made-to-order');
            await settle(owner);
            await expect(notice).toHaveCount(0);

            await page.goto('/');
            await settle(page);
            await expect(
                page
                    .getByRole('navigation', { name: 'Footer' })
                    .getByRole('link', { name: 'Made to order' }),
            ).toBeVisible();

            // A visitor has one of the series in her cart (the shop open
            // for it, and closed again at the end).
            await openShop(request);
            await page.goto(`${address}?style=sheep`);
            await settle(page);
            await page
                .getByRole('button', { name: `Add ${series.title} to cart` })
                .click();
            await expect(
                page.locator('[data-test="cart-answer"]').getByRole('status'),
            ).toContainText('in your cart');

            // Off: no link anywhere, and neither page is on the site.
            await offer('Off');

            await page.goto('/');
            await settle(page);
            await expect(toTheList).toHaveCount(0);
            await expect(
                page.getByRole('link', { name: 'Made to order' }),
            ).toHaveCount(0);

            for (const gone of ['/made-to-order', address]) {
                const response = await page.goto(gone);
                await settle(page);
                expect(response?.status(), gone).toBe(404);
                await expect(
                    page.locator('[data-test="series-card"]'),
                ).toHaveCount(0);
                await expect(page.locator('main')).not.toContainText(
                    series.title,
                );
                await expect(toTheList).toHaveCount(0);
            }

            // What was in her cart already stays there, says why it cannot
            // be ordered, and goes when she removes it (D-253): nothing
            // from it is checked out.
            await page.goto('/cart');
            await settle(page);
            const line = page.locator('[data-test="cart-line"]');
            await expect(line).toHaveCount(1);
            await expect(
                line.locator('[data-test="cart-line-problem"]'),
            ).toHaveText(
                'Something in your cart is no longer offered on the site, so it cannot be ordered. Please remove it to go on.',
            );
            await expect(line).not.toContainText(series.title);
            await expect(
                page.getByRole('button', { name: 'Check out' }),
            ).toBeDisabled();
            await line.getByRole('button', { name: /^Remove/ }).click();
            await expect(line).toHaveCount(0);
            await expect(page.locator('main')).toContainText(
                'Your cart is empty.',
            );

            // The studio's own list is as it was, and says plainly that
            // visitors see none of it.
            await owner.goto('/studio/made-to-order');
            await settle(owner);
            await expect(notice).toBeVisible();
            await expect(notice).toContainText('Made to order is off');
            await expect(
                owner
                    .getByRole('list', { name: 'Made-to-order series' })
                    .getByText(series.title),
            ).toBeVisible();
            await expect(
                owner.getByRole('button', { name: 'Add a series' }),
            ).toBeEnabled();
            await expectNoSidewaysScroll(owner);

            // On again: everything that was on the site is back.
            await offer('On');

            await page.goto('/made-to-order');
            await settle(page);
            await expect(
                page
                    .locator('[data-test="series-card"]')
                    .filter({ hasText: series.title }),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('navigation', { name: 'Footer' })
                    .getByRole('link', { name: 'Made to order' }),
            ).toBeVisible();
            expect((await page.goto(address))?.status()).toBe(200);
            await owner.goto('/studio/made-to-order');
            await settle(owner);
            await expect(notice).toHaveCount(0);

            expect(problems).toEqual([]);
            expect(studioProblems).toEqual([]);
        } finally {
            await closeShop(request);
            await studio.close();
        }
    },
);
