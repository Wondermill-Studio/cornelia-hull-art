import { expect } from '@playwright/test';
import type { Browser, Page } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import {
    chooser,
    describePhotos,
    drawnImage,
    saveState,
    waitUntilPrepared,
} from './artwork-support';
import { signedInAs, test } from './auth';
import { whole } from './public-support';
import {
    animals,
    changeSeriesPrice,
    checkOut,
    chooseStyle,
    expectNoSidewaysScroll,
    expectPaid,
    makeSeries,
    open,
    openShop,
    pictures,
    titleFor,
    watchShop,
} from './shop-support';
import {
    findCroppedArtwork,
    loadEverything,
    settle,
    watchForProblems,
} from './support';

/**
 * Made to order (Phase 5, work package 6), with the shop on: Cornelia
 * makes a series with its styles and photographs in the studio and puts
 * it on the site; a visitor chooses a style, writes a note, and buys a
 * piece through the test payment page; the studio's order says which
 * style, what she wrote, and that it is to be made. No money moves and
 * every buyer is made up.
 */

test.beforeAll(async ({ request }) => {
    await openShop(request);
});

const SHOTS = 'storage/app/browser/screenshots/made-to-order';

/** The picture the viewer shows large. */
const mainPicture = (page: Page) => page.locator('main figure img').first();
const lines = (page: Page) => page.locator('[data-test="cart-line"]');
const answer = (page: Page) => page.locator('[data-test="cart-answer"]');

/** Nothing wider than the window, and every photograph whole. */
async function expectFits(page: Page): Promise<void> {
    await expectNoSidewaysScroll(page);
    const artwork = await findCroppedArtwork(page, 'main img');
    expect(artwork.found).toEqual([]);
}

async function shot(page: Page, name: string, project: string): Promise<void> {
    await page.screenshot({
        path: `${SHOTS}/${name}-${project.replace('shop-', '')}.png`,
        fullPage: true,
    });
}

/** A visitor in a browser of her own, signed in to nothing. */
async function visitor(browser: Browser) {
    const context = await browser.newContext({
        storageState: { cookies: [], origins: [] },
    });
    const page = await context.newPage();

    return { context, page, problems: watchShop(page) };
}

test.describe('in the studio', () => {
    test.use({ storageState: signedInAs('editor') });

    test('a series is made with two styles and their photographs, put on the site, and shown there', async ({
        page,
        browser,
    }, testInfo) => {
        test.setTimeout(180_000);
        const project = testInfo.project.name;
        const problems = watchForProblems(page, {
            // "Put on the site" pressed before a price is given, on purpose.
            expected: [
                {
                    status: 422,
                    path: /^\/studio\/made-to-order\/\d+\/publish$/,
                },
            ],
        });
        const title = titleFor(testInfo, 'Felted Friends');

        // The menu leads to the list; "Add a series" opens a new draft.
        await page.goto('/studio/made-to-order');
        await settle(page);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Made to order' }),
        ).toBeVisible();
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);

        await page
            .getByRole('button', { name: 'Add a series' })
            .first()
            .click();
        await page.waitForURL(/\/studio\/made-to-order\/\d+\/edit$/);
        await settle(page);
        const id = Number(/made-to-order\/(\d+)\//.exec(page.url())?.[1]);

        await page.getByRole('textbox', { name: /^Title/ }).fill(title);
        await page
            .getByRole('textbox', { name: /^A sentence about it/ })
            .fill('Small felted animals, each made by hand.');

        // Two styles; the second adds to the price.
        for (const name of ['Pig', 'Sheep']) {
            await page
                .getByRole('textbox', { name: /^A new style/ })
                .fill(name);
            await page.getByRole('button', { name: 'Add the style' }).click();
        }
        const rows = page.locator('[data-slot="style-row"]');
        await expect(rows).toHaveCount(2);
        await rows
            .nth(1)
            .getByRole('textbox', { name: /^Adds to the price/ })
            .fill('10');

        // Two photographs: the first shows the pig, the second both.
        await chooser(page).setInputFiles([
            await drawnImage(page, { seed: 611 }),
            await drawnImage(page, {
                seed: 612,
                type: 'image/jpeg',
                width: 240,
                height: 320,
            }),
        ]);
        await waitUntilPrepared(page, 2);
        await describePhotos(page, [
            'A felted pig on a table',
            'A felted pig beside a felted sheep',
        ]);
        const ticks = (photo: number) =>
            page.getByRole('group', {
                name: `Which styles does photo ${photo} show?`,
            });
        await ticks(1).getByRole('checkbox', { name: 'Pig' }).check();
        await ticks(2).getByRole('checkbox', { name: 'Pig' }).check();
        await ticks(2).getByRole('checkbox', { name: 'Sheep' }).check();

        // Before a price is given, it cannot go on the site, and says why.
        await page
            .locator('[data-field="order_mode"] label')
            .filter({ hasText: 'Bought directly' })
            .click();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
            timeout: 20_000,
        });
        await page.getByRole('button', { name: 'Put on the site' }).click();
        // The refusal is answered in the one box of what is missing, which
        // becomes the alert; there is no second list under it (AU-51).
        const missing = page.locator('[data-slot="missing-list"]');
        await expect(missing).toHaveAttribute('role', 'alert');
        await expect(missing).toContainText(
            "The series can't go on the site yet.",
        );
        await expect(missing).toContainText('Give a price');
        await expect(page.locator('[data-slot="series-message"]')).toHaveCount(
            0,
        );
        expect(await accessibilityFindings(page)).toEqual([]);

        await page.getByRole('textbox', { name: /^Price of one/ }).fill('85');
        await page
            .getByRole('textbox', { name: /^How long making one takes/ })
            .fill('About three weeks.');
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
            timeout: 20_000,
        });
        await expectNoSidewaysScroll(page);
        expect(
            (await findCroppedArtwork(page, '[data-slot="photo-tile"] img'))
                .found,
        ).toEqual([]);
        await shot(page, 'studio-editor', project);

        await page.getByRole('button', { name: 'Put on the site' }).click();
        await expect(page.getByText('is on the site now.')).toBeVisible({
            timeout: 30_000,
        });
        await expect(
            page.locator('[data-test="series-address"]'),
        ).toContainText('/made-to-order/felted-friends');
        expect(await accessibilityFindings(page)).toEqual([]);

        // The list names it, on the site, with its styles and its price.
        await page.goto('/studio/made-to-order');
        await settle(page);
        const row = page
            .getByRole('list', { name: 'Made-to-order series' })
            .getByRole('listitem')
            .filter({ hasText: title });
        await expect(row).toContainText('Bought directly');
        await expect(row).toContainText('$85');
        await expect(row).toContainText('2 styles');
        await expectNoSidewaysScroll(page);
        await shot(page, 'studio-list', project);
        expect(await accessibilityFindings(page)).toEqual([]);

        // And a visitor sees it: the sheep's photograph first for the sheep.
        const guest = await visitor(browser);

        try {
            await open(guest.page, '/made-to-order');
            const card = guest.page
                .locator('[data-test="series-card"]')
                .filter({ hasText: title });
            await expect(card).toContainText('From $85');
            await card.getByRole('link').first().click();
            await guest.page.waitForURL(/\/made-to-order\/felted-friends/);
            await whole(guest.page);
            await expect(mainPicture(guest.page)).toHaveAttribute(
                'alt',
                'A felted pig on a table',
            );
            await chooseStyle(guest.page, 'Sheep');
            await expect(mainPicture(guest.page)).toHaveAttribute(
                'alt',
                'A felted pig beside a felted sheep',
            );
            await expect(
                guest.page.locator('[data-test="series-price"]'),
            ).toHaveText('$95');
            expect(guest.problems).toEqual([]);
        } finally {
            await guest.context.close();
        }

        expect(id).toBeGreaterThan(0);
        expect(problems).toEqual([]);
    });
});

test.describe('a visitor', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('chooses a style, writes a note, changes it in the cart, and buys; the studio sees what to make', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.setTimeout(180_000);
        const project = testInfo.project.name;
        const problems = watchShop(page);
        const title = titleFor(testInfo, 'Felted Animals');
        const series = await animals(request, title);
        const path = `/made-to-order/${series.slug}`;

        // No style chosen: the first photograph, where prices start, and
        // nothing is added without one.
        await open(page, path);
        await expect(page).toHaveTitle(new RegExp(`^${title}`));
        await expect(mainPicture(page)).toHaveAttribute('alt', /pig alone$/);
        await expect(page.locator('[data-test="series-price"]')).toHaveText(
            'From $85',
        );
        await expect(page.locator('main article')).toContainText(
            'Made for you after you order, then sent. About three weeks',
        );
        await expectFits(page);
        await shot(page, 'series', project);
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(answer(page).getByRole('alert')).toHaveText(
            'Please choose a style first.',
        );

        // The sheep: its photographs come first and its first is the main
        // picture; the others can still be looked at; the address says so.
        await chooseStyle(page, 'Sheep');
        await expect(page).toHaveURL(new RegExp(`${path}\\?style=sheep$`));
        await expect(mainPicture(page)).toHaveAttribute('alt', /sheep alone$/);
        await expect(page.locator('[data-test="series-price"]')).toHaveText(
            '$95',
        );
        const views = page.getByRole('radiogroup', {
            name: 'Photographs of this series',
        });
        await expect(views.getByRole('radio')).toHaveText([
            'View 1',
            'View 2',
            'View 3',
        ]);
        for (const [at, caption] of [
            'Sheep alone',
            'Both together',
            'Pig alone',
        ].entries()) {
            await expect(views.getByRole('radio').nth(at)).toHaveAccessibleName(
                `View ${at + 1}: ${caption}`,
            );
        }
        // Those are the captions written for visitors. The studio's own
        // labels for the same photographs are nowhere on the page.
        for (const label of ['pig crop', 'sheep crop', 'pair, retake']) {
            await expect(page.locator('body')).not.toContainText(label);
        }
        await views.getByRole('radio', { name: 'Pig alone' }).click();
        await expect(mainPicture(page)).toHaveAttribute('alt', /pig alone$/);
        await expectFits(page);

        // A reload keeps the style, and starts again at its first photograph.
        await page.reload();
        await settle(page);
        await whole(page);
        await expect(
            page.getByRole('heading', { name: 'Style: Sheep' }),
        ).toBeVisible();
        await expect(mainPicture(page)).toHaveAttribute('alt', /sheep alone$/);

        // A note that cannot be taken is answered respectfully, and what
        // she wrote is still there to change.
        const note = page.getByRole('textbox', {
            name: /Anything you would like Cornelia to know/,
        });
        await note.fill('Please make it XXX themed');
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(page.locator('[data-test="note-error"]')).toHaveText(
            'Cornelia cannot take this request as it is written. Please word your note differently, or leave it out and write to her instead.',
        );
        await expect(note).toHaveValue('Please make it XXX themed');
        await expect(answer(page).getByRole('status')).toBeEmpty();
        await expectFits(page);
        await shot(page, 'series-note-refused', project);

        // Too long is said by the count before anything is sent.
        await note.fill('x'.repeat(501));
        await expect(page.locator('[data-test="note-count"]')).toHaveText(
            '1 character too many. A note can have up to 500.',
        );

        await note.fill('A pink ribbon, please <b>bold</b>');
        await page.getByLabel('How many').fill('2');
        await pictures(page);
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(answer(page).getByRole('status')).toContainText(
            `2 of “${title}” (Sheep) are in your cart.`,
        );
        await expect(note).toHaveValue('');

        // The cart: the style, the note as plain text, the price of two.
        await page.getByRole('link', { name: 'See your cart' }).click();
        await expect(page).toHaveURL(/\/cart$/);
        await whole(page);
        await expect(lines(page)).toHaveCount(1);
        await expect(lines(page)).toContainText(title);
        await expect(lines(page)).toContainText(
            'Made to order, Sheep · $95.00 each',
        );
        const cartNote = lines(page).getByRole('textbox');
        await expect(cartNote).toHaveValue('A pink ribbon, please <b>bold</b>');
        await expect(lines(page).locator('b')).toHaveCount(0);
        await expect(page.locator('[data-test="cart-total"]')).toHaveText(
            '$205.00',
        );
        await expectFits(page);

        // The note is changed here; a refused one is answered the same way.
        await cartNote.fill('xxx');
        await lines(page)
            .getByRole('button', { name: /^Save note/ })
            .click();
        await expect(
            lines(page).locator('[data-test="note-error"]'),
        ).toHaveText(
            'Cornelia cannot take this request as it is written. Please word your note differently, or leave it out and write to her instead.',
        );
        await shot(page, 'cart-note-refused', project);
        await cartNote.fill('A blue ribbon instead, please.');
        await lines(page)
            .getByRole('button', { name: /^Save note/ })
            .click();
        await expect(
            lines(page).locator('[data-test="cart-note-status"]'),
        ).toHaveText('Your note is saved.');
        await expect(
            lines(page).locator('[data-test="note-error"]'),
        ).toBeEmpty();
        await shot(page, 'cart', project);

        // The line leads back to the series with her style.
        await expect(
            lines(page).getByRole('link', { name: title }).first(),
        ).toHaveAttribute('href', `${path}?style=sheep`);

        // Paid through the test payment page.
        await checkOut(page);
        await expect(page.locator('[data-test="fake-total"]')).toHaveText(
            '$205.00',
        );
        await page.getByRole('button', { name: 'Pay $205.00 (test)' }).click();
        await expectPaid(page);
        await settle(page);
        await expect(page.locator('main article')).toContainText(
            'What is made to order will be made for you first.',
        );
        const line = page.locator('[data-test="order-line"]');
        await expect(line).toContainText(title);
        await expect(line).toContainText('Made to order, Sheep');
        await expect(line.locator('[data-test="order-line-note"]')).toHaveText(
            'Your note: A blue ribbon instead, please.',
        );
        await expect(line).toContainText(
            'Made for you, then sent. About three weeks',
        );
        await expectFits(page);
        await shot(page, 'order', project);
        const number = /Order (\d{4}-\d{4})/.exec(
            await page.locator('main article').innerText(),
        )?.[1];
        expect(number).toBeTruthy();

        // Nothing was held: the series can be ordered again at once.
        await open(page, `${path}?style=sheep`);
        await expect(
            page.getByRole('button', { name: `Add ${title} to cart` }),
        ).toBeEnabled();

        // The studio: the style, her note, and that it is to be made.
        const studio = await browser.newContext({
            storageState: signedInAs('administrator'),
        });
        const desk = await studio.newPage();
        const deskProblems = watchForProblems(desk);

        try {
            await desk.goto(`/studio/orders?search=${number}`);
            await settle(desk);
            const row = desk
                .getByRole('list', { name: 'Orders' })
                .getByRole('listitem')
                .filter({ hasText: `Order ${number}` });
            await expect(row).toHaveCount(1);
            await expect(row).toContainText(title);
            await expect(row.locator('[data-test="order-next"]')).toHaveText(
                'Make what is made to order, then pack the order and send it, and mark it as sent.',
            );
            await row.getByRole('link').click();
            await desk.waitForURL(/\/studio\/orders\/\d+$/);
            await settle(desk);
            const ordered = desk.locator('[data-test="order-line"]');
            await expect(ordered).toContainText(title);
            await expect(ordered).toContainText('Made to order, Sheep');
            await expect(
                ordered.locator('[data-test="order-line-note"]'),
            ).toHaveText('The buyer’s note: A blue ribbon instead, please.');
            await expect(ordered).toContainText(
                'The buyer was told: About three weeks',
            );
            await expect(
                desk.locator('[data-test="order-line-state"]'),
            ).toHaveText('To make, then send');
            await expect(
                desk.getByRole('button', { name: 'This will not be made…' }),
            ).toBeVisible();
            await expectNoSidewaysScroll(desk);
            expect(await accessibilityFindings(desk)).toEqual([]);
            await shot(desk, 'studio-order', project);
            expect(deskProblems).toEqual([]);
        } finally {
            await studio.close();
        }

        expect(problems).toEqual([]);
    });

    test('a price that changes after it is in her cart is shown before anything is ordered', async ({
        page,
        request,
    }, testInfo) => {
        test.setTimeout(120_000);
        const problems = watchShop(page);
        const title = titleFor(testInfo, 'Painted Ornaments');
        // No styles, and no note asked for.
        const series = await makeSeries(request, title, {
            price: 3000,
            notes: false,
            photos: [{ label: 'Front' }, { label: 'Back' }],
        });

        await open(page, `/made-to-order/${series.slug}`);
        await expect(page.locator('[data-test="series-price"]')).toHaveText(
            '$30',
        );
        await expect(
            page.getByRole('navigation', { name: 'Styles' }),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-test="series-order-form"]'),
        ).toBeVisible();
        await expect(
            page
                .locator('[data-test="series-order-form"]')
                .getByRole('textbox'),
        ).toHaveCount(0);

        // More than one cart line may hold.
        await page.getByLabel('How many').fill('6');
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(answer(page).getByRole('alert')).toHaveText(
            'Choose how many, from 1 to 5.',
        );
        await page.getByLabel('How many').fill('1');
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(answer(page).getByRole('status')).toContainText(
            `“${title}” is in your cart.`,
        );

        await open(page, '/cart');
        await expect(page.locator('[data-test="cart-total"]')).toHaveText(
            '$45.00',
        );
        await expect(
            lines(page).locator('[data-test="cart-note-form"]'),
        ).toHaveCount(0);

        await changeSeriesPrice(request, series.id, 3500);
        await pictures(page);
        await page.getByRole('button', { name: 'Check out' }).click();
        await expect(page.locator('[data-test="cart-notices"]')).toContainText(
            `The price of “${title}” has changed from $30.00 to $35.00. Your cart now shows the new price.`,
        );
        await expect(page).toHaveURL(/\/cart$/);
        await expect(page.locator('[data-test="cart-total"]')).toHaveText(
            '$50.00',
        );
        await expectFits(page);

        expect(problems).toEqual([]);
    });

    test('the list is an exhibition as the gallery is: its panel, its tiles, and a series’ photographs gone through inside its tile', async ({
        page,
        request,
    }, testInfo) => {
        test.setTimeout(120_000);
        const problems = watchShop(page);
        const title = titleFor(testInfo, 'Exhibited Animals');
        const series = await animals(request, title);

        await open(page, '/made-to-order');

        // One panel, named by the title, over the theme's scenery; one
        // sentence says what made to order means; no filters.
        const panel = page.getByRole('region', { name: 'Made to order' });
        await expect(panel).toHaveAttribute('data-variant', 'glass');
        await expect(
            panel.getByRole('heading', { level: 1, name: 'Made to order' }),
        ).toBeVisible();
        await expect(
            panel.locator('[data-test="made-to-order-intro"]'),
        ).toContainText('makes by hand');
        await expect(panel.getByRole('group', { name: /^Filter/ })).toHaveCount(
            0,
        );

        // Its tile: a link to the series, its price, and a dot for each
        // photograph; the first is shown, whole.
        const list = panel.getByRole('list', { name: 'Made-to-order series' });
        const card = list
            .locator('[data-test="series-card"]')
            .filter({ hasText: title });
        await card.scrollIntoViewIfNeeded();
        await expect(card.getByRole('link').first()).toHaveAttribute(
            'href',
            `/made-to-order/${series.slug}`,
        );
        await expect(
            card.locator('[data-test="series-card-price"]'),
        ).toHaveText('From $85');
        await expect(card).not.toContainText('Made to order');

        const frame = card.locator('[data-photo-frame]');
        const dots = card
            .getByRole('group', { name: `Photos of ${title}` })
            .getByRole('button');
        await expect(dots).toHaveCount(3);
        await expect(frame).toHaveAttribute('data-photo-shown', '1');
        await expect(frame.locator('img').first()).toHaveAttribute(
            'draggable',
            'false',
        );
        await expectFits(page);

        // By the dots and the keys, as in the gallery; the tile keeps its
        // size and the address does not change.
        const before = await card.boundingBox();
        await dots.nth(1).click();
        await expect(frame).toHaveAttribute('data-photo-shown', '2');
        await expect(dots.nth(1)).toHaveAttribute('aria-current', 'true');
        await page.keyboard.press('ArrowRight');
        await expect(frame).toHaveAttribute('data-photo-shown', '3');
        await page.keyboard.press('ArrowRight');
        await expect(frame).toHaveAttribute('data-photo-shown', '1');
        expect(await card.boundingBox()).toEqual(before);
        await expect(page).toHaveURL(/\/made-to-order$/);

        // By a drag across the picture: the next photograph, and the
        // click that ends the drag does not follow the link.
        const box = (await frame.boundingBox())!;
        const y = box.y + box.height / 2;
        await page.mouse.move(box.x + box.width * 0.8, y);
        await page.mouse.down();
        await page.mouse.move(box.x + box.width * 0.5, y, { steps: 6 });
        await page.mouse.move(box.x + box.width * 0.2, y, { steps: 6 });
        await page.mouse.up();
        await expect(frame).toHaveAttribute('data-photo-shown', '2');
        await expect(page).toHaveURL(/\/made-to-order$/);
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);

        // The tile leads to the series, where a style still brings its own
        // photographs first. Pressed on its title: on a phone the words
        // are as tall as the picture, so the middle of the tile is the
        // row of dots, which change the photograph and are not the link.
        await card.getByRole('link').first().getByText(title).click();
        await page.waitForURL(new RegExp(`/made-to-order/${series.slug}$`));
        await whole(page);
        await chooseStyle(page, 'Sheep');
        await expect(mainPicture(page)).toHaveAttribute('alt', /sheep alone$/);

        expect(problems).toEqual([]);
    });

    test('a series she agrees first shows no way to pay, and leads to its request form', async ({
        page,
        request,
    }, testInfo) => {
        test.setTimeout(120_000);
        const project = testInfo.project.name;
        const problems = watchShop(page);
        const title = titleFor(testInfo, 'Portrait Stones');
        const series = await animals(request, title, { direct: false });

        await open(page, `/made-to-order/${series.slug}`);
        await expect(page.locator('[data-test="series-price"]')).toHaveText(
            'From $85',
        );
        await expect(
            page.locator('[data-test="series-order-form"]'),
        ).toHaveCount(0);
        await expect(page.getByRole('button', { name: /to cart/ })).toHaveCount(
            0,
        );
        await chooseStyle(page, 'Sheep');
        await expect(page.locator('[data-test="series-price"]')).toHaveText(
            'From $85',
        );
        const ask = page.locator('[data-test="series-by-request"]');
        await expect(ask).toContainText(
            'Cornelia agrees each piece from this series with you before anything is paid.',
        );
        await expectFits(page);
        await shot(page, 'series-by-request', project);
        await loadEverything(page);
        await ask.getByRole('link', { name: 'Ask for one' }).click();
        // Its own request form, with the style she was looking at
        // (shop-requests.spec.ts follows a request from there).
        await expect(page).toHaveURL(
            new RegExp(`/made-to-order/${series.slug}/request\\?style=sheep$`),
        );
        await settle(page);
        await expect(
            page.getByRole('heading', {
                level: 1,
                name: `Ask for a piece from ${title}`,
            }),
        ).toBeVisible();
        await expect(page.locator('[data-test="asked-series"]')).toContainText(
            title,
        );
        await expect(page.getByLabel('Which style')).toHaveValue('sheep');
        await expectNoSidewaysScroll(page);

        expect(problems).toEqual([]);
    });
});
