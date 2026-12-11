import type {
    APIRequestContext,
    Browser,
    BrowserContext,
    Page,
    Request,
} from '@playwright/test';
import { expect } from '@playwright/test';
import type { Person } from './auth';
import {
    answerTwoFactorChallenge,
    createPerson,
    newSignedInContext,
    password,
    signedInAs,
    submitSignInFor,
    test,
} from './auth';
import {
    changePageElsewhere,
    createPage,
    editUrl,
    introField,
    isSave,
    openEditor,
    recoveryKeys,
    saveState,
    saveUrlPattern,
    sleep,
    storedPage,
    titleField,
    uniqueTitle,
} from './saving';

/**
 * The save mechanism (work package 5; plan section 7, "Autosave and
 * recovery"), proven on a page's title and introduction. Each test makes a
 * page of its own through the fixture routes and checks what the database
 * holds, not only what the screen says.
 *
 * Viewport makes no difference to saving, so these run on the desktop
 * project only. They start signed in as the editor (auth.ts: a copy of the
 * saved session each); every test that signs out or signs in again does so
 * as a person of its own (signedInPerson).
 */
test.use({ storageState: signedInAs('editor') });

test.beforeEach(({ page: _page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'one viewport is enough');
});

test.describe('a draft saves itself', () => {
    test(
        'rapid typing is coalesced into a few saves and stores exactly what was typed',
        { tag: '@gate' },
        async ({ page, request }, testInfo) => {
            const created = await createPage(request, {
                title: uniqueTitle(testInfo, 'Coalesce'),
            });
            const saves: string[] = [];
            page.on('request', (r) => {
                if (isSave(created.id, r.method(), r.url())) {
                    saves.push(r.postData() ?? '');
                }
            });

            await openEditor(page, created.id);
            await expect(saveState(page)).toHaveAttribute(
                'data-status',
                'saved',
            );

            const typed = 'Watercolour classes in the old barn, Saturdays';
            await titleField(page).fill('');
            await titleField(page).pressSequentially(typed, { delay: 25 });

            await expect
                .poll(async () => (await storedPage(request, created.id)).title)
                .toBe(typed);
            await expect(saveState(page)).toHaveAttribute(
                'data-status',
                'saved',
            );
            await expect(saveState(page)).toContainText('Saved');

            // One save per pause in typing, not one per key.
            expect(saves.length).toBeGreaterThanOrEqual(1);
            expect(saves.length).toBeLessThanOrEqual(3);
            await expect(titleField(page)).toHaveValue(typed);
        },
    );

    test('a late answer never undoes newer typing, and only one save is on its way at a time', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Late'),
        });
        let inFlight = 0;
        let mostInFlight = 0;
        let first = true;

        page.on('request', (r) => {
            if (isSave(created.id, r.method(), r.url())) {
                inFlight++;
                mostInFlight = Math.max(mostInFlight, inFlight);
            }
        });
        const done = (r: Request) => {
            if (isSave(created.id, r.method(), r.url())) {
                inFlight--;
            }
        };
        page.on('requestfinished', done);
        page.on('requestfailed', done);

        // The first answer arrives two seconds after the server stored it.
        await page.route(saveUrlPattern(created.id), async (route) => {
            if (first) {
                first = false;
                const response = await route.fetch();
                await sleep(2_000);
                await route.fulfill({ response });

                return;
            }

            await route.continue();
        });

        await openEditor(page, created.id);
        await titleField(page).fill('First words');
        // Wait until the first save is on its way, then keep typing.
        await expect.poll(() => inFlight).toBe(1);
        await titleField(page).fill('First words, then more words');
        await introField(page).fill('An introduction typed meanwhile');

        // The late answer arrives; what she typed stays.
        await sleep(2_200);
        await expect(titleField(page)).toHaveValue(
            'First words, then more words',
        );

        await expect
            .poll(async () => {
                const stored = await storedPage(request, created.id);

                return [stored.title, stored.intro];
            })
            .toEqual([
                'First words, then more words',
                'An introduction typed meanwhile',
            ]);
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        await expect(titleField(page)).toHaveValue(
            'First words, then more words',
        );
        expect(mostInFlight).toBe(1);
    });

    test('a save whose answer is lost is sent again with the same id and applied once', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Lost answer'),
        });
        const bodies: Array<{ save_id: string; lock_version: number }> = [];
        let dropped = false;

        page.on('request', (r) => {
            if (isSave(created.id, r.method(), r.url())) {
                bodies.push(r.postDataJSON() as (typeof bodies)[number]);
            }
        });
        // The server stores the first save, but its answer never arrives.
        await page.route(saveUrlPattern(created.id), async (route) => {
            if (!dropped) {
                dropped = true;
                await route.fetch();
                await route.abort('connectionreset');

                return;
            }

            await route.continue();
        });

        await openEditor(page, created.id);
        await titleField(page).fill('Stored once');

        await expect(saveState(page)).toContainText('Not saved yet');
        await expect(saveState(page)).toContainText('Trying again');
        await page.getByRole('button', { name: 'Try now' }).click();

        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        expect(bodies.length).toBeGreaterThanOrEqual(2);
        expect(bodies[1].save_id).toBe(bodies[0].save_id);
        expect(bodies[1].lock_version).toBe(bodies[0].lock_version);

        const stored = await storedPage(request, created.id);
        expect(stored.title).toBe('Stored once');
        expect(stored.lock_version).toBe(created.lock_version + 1);
        expect(stored.last_save_id).toBe(bodies[0].save_id);
    });

    test('offline: "Not saved yet", typing goes on, and it saves when the connection returns', async ({
        page,
        context,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Offline'),
        });

        // Every save sent, in order.
        const sent: { saveId: string; intro: unknown }[] = [];
        page.on('request', (sentRequest) => {
            if (isSave(created.id, sentRequest.method(), sentRequest.url())) {
                sent.push(sentBody(sentRequest));
            }
        });

        await openEditor(page, created.id);
        await context.setOffline(true);
        await titleField(page).fill('Typed while offline');

        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
        await expect(saveState(page)).toContainText(
            'Not saved yet. Trying again…',
        );
        await expect(
            page.getByRole('button', { name: 'Try now' }),
        ).toBeVisible();

        // Typing is not interrupted.
        await introField(page).pressSequentially('and more, still offline');
        await expect(introField(page)).toHaveValue('and more, still offline');
        expect((await storedPage(request, created.id)).title).toBe(
            created.title,
        );

        // Back online, the queue first sends again, exactly as it was (same
        // save_id), the save it never heard back about, and only then her
        // newer words: two requests, one after the other (save-queue.ts).
        // So wait for the answer to the one that carries everything rather
        // than for a fixed time: a slow answer to the first once made a
        // five-second wait give up with the introduction still on its way.
        const everything = page.waitForResponse(
            (response) =>
                isSave(
                    created.id,
                    response.request().method(),
                    response.url(),
                ) &&
                sentBody(response.request()).intro ===
                    'and more, still offline',
        );
        await context.setOffline(false);

        expect((await everything).status()).toBe(200);
        const stored = await storedPage(request, created.id);
        expect([stored.title, stored.intro]).toEqual([
            'Typed while offline',
            'and more, still offline',
        ]);
        // Every save before that one was the first, unanswered one, unchanged.
        const last = sent.length - 1;
        expect(sent[last].intro).toBe('and more, still offline');
        expect(sent.slice(0, last).map((save) => save.saveId)).toEqual(
            Array(last).fill(sent[0].saveId),
        );
        expect(sent[0].intro).toBe('');
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
    });

    test('a save the server fails five times running is given up, said plainly, and her next change still saves', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Stuck'),
        });
        const sent: { saveId: string; intro: unknown }[] = [];
        let failing = true;

        page.on('request', (sentRequest) => {
            if (isSave(created.id, sentRequest.method(), sentRequest.url())) {
                sent.push(sentBody(sentRequest));
            }
        });
        // The server fails every save until it is mended.
        await page.route(saveUrlPattern(created.id), async (route) => {
            if (failing) {
                await route.fulfill({ status: 500, body: 'Server error' });

                return;
            }

            await route.continue();
        });

        await openEditor(page, created.id);
        await introField(page).fill('The change the server fails');

        // Try now, rather than waiting out the back-off each time.
        const notice = page.locator('[data-problem="stuck"]');
        for (let attempt = 1; attempt < 5; attempt++) {
            await expect.poll(() => sent.length).toBe(attempt);
            await page.getByRole('button', { name: 'Try now' }).click();
        }

        await expect(notice).toBeVisible();
        await expect(notice).toHaveAttribute('role', 'alert');
        await expect(notice).toContainText('This change could not be saved.');
        await expect(notice).toContainText(
            'tell the person who looks after the site',
        );
        expect(sent).toHaveLength(5);
        expect(new Set(sent.map((save) => save.saveId)).size).toBe(1);
        // What she typed stays, here and in this browser's recovery data.
        await expect(introField(page)).toHaveValue(
            'The change the server fails',
        );
        expect(await recoveryKeys(page)).toHaveLength(1);

        // Given up: not sent again by itself, even after the back-off.
        await sleep(5_000);
        expect(sent).toHaveLength(5);

        // The server is mended; her next change goes as a new save.
        failing = false;
        await introField(page).fill('A later change');
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
            timeout: 20_000,
        });
        await expect(notice).toHaveCount(0);
        expect(sent).toHaveLength(6);
        expect(sent[5].saveId).not.toBe(sent[0].saveId);
        expect(sent[5].intro).toBe('A later change');
        const stored = await storedPage(request, created.id);
        expect(stored.intro).toBe('A later change');
        expect(stored.last_save_id).toBe(sent[5].saveId);
    });

    test('a save the server refuses outright is sent once, said plainly, and goes again only when she asks or changes something', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Refused'),
        });
        const sent: { saveId: string; intro: unknown }[] = [];
        let refusing = true;

        page.on('request', (sentRequest) => {
            if (isSave(created.id, sentRequest.method(), sentRequest.url())) {
                sent.push(sentBody(sentRequest));
            }
        });
        // "Too many requests": an answer the save contract does not name.
        await page.route(saveUrlPattern(created.id), async (route) => {
            if (refusing) {
                await route.fulfill({
                    status: 429,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'Too Many Attempts.' }),
                });

                return;
            }

            await route.continue();
        });

        await openEditor(page, created.id);
        await introField(page).fill('The change the server refuses');

        await expect(saveState(page)).toHaveAttribute('data-status', 'failed');
        expect(sent).toHaveLength(1);

        // Not sent again by itself. (Before, a draft asked again at once,
        // for as long as the page stayed open.)
        await sleep(4_000);
        expect(sent).toHaveLength(1);
        await expect(saveState(page)).toContainText(
            'It is sent again when you change something, or with “Try now”.',
        );
        // What she typed stays, here and in this browser's recovery data.
        await expect(introField(page)).toHaveValue(
            'The change the server refuses',
        );
        expect(await recoveryKeys(page)).toHaveLength(1);

        // She asks: once more, as a new save, and once only.
        await page.getByRole('button', { name: 'Try now' }).click();
        await expect.poll(() => sent.length).toBe(2);
        expect(sent[1].saveId).not.toBe(sent[0].saveId);
        await expect(saveState(page)).toHaveAttribute('data-status', 'failed');
        await sleep(2_000);
        expect(sent).toHaveLength(2);

        // A change is sent by itself, as it always is; refused again, it
        // waits again.
        await introField(page).fill('Changed, and still refused');
        await expect.poll(() => sent.length).toBe(3);
        await expect(saveState(page)).toHaveAttribute('data-status', 'failed');
        await sleep(2_000);
        expect(sent).toHaveLength(3);

        // The server takes saves again; her next change is saved.
        refusing = false;
        await introField(page).fill('A later change');
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
            timeout: 20_000,
        });
        expect(sent).toHaveLength(4);
        expect((await storedPage(request, created.id)).intro).toBe(
            'A later change',
        );
    });

    test('a validation error shows beside the field, keeps what she typed, and the valid field is still saved', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Too long'),
        });
        const tooLong = 'A title far too long '.repeat(7);

        await openEditor(page, created.id);
        await titleField(page).fill(tooLong);
        await introField(page).fill('A short introduction');

        const message = page.getByText(
            'Keep the title to 120 characters or fewer.',
        );
        await expect(message).toBeVisible();
        await expect(titleField(page)).toHaveAttribute('aria-invalid', 'true');
        await expect(titleField(page)).toHaveValue(tooLong);
        await expect(saveState(page)).toHaveAttribute('data-status', 'failed');
        await expect(saveState(page)).toContainText(
            'Check the highlighted field.',
        );

        let stored = await storedPage(request, created.id);
        expect(stored.title).toBe(created.title);
        expect(stored.intro).toBe('A short introduction');

        await titleField(page).fill('A title of a sensible length');
        await expect(message).toBeHidden();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        stored = await storedPage(request, created.id);
        expect(stored.title).toBe('A title of a sensible length');
    });

    test('Put on the site waits for the pending save and publishes the latest words', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Publish'),
            body: '<p>Saturday classes.</p>',
        });
        const events: string[] = [];

        page.on('request', (r) => {
            if (isSave(created.id, r.method(), r.url())) {
                events.push('save sent');
            } else if (
                r.url().endsWith(`/studio/pages/${created.id}/publish`)
            ) {
                events.push('publish sent');
            }
        });
        // Saves are slow to answer, so the save is still pending when she
        // presses the button.
        await page.route(saveUrlPattern(created.id), async (route) => {
            const response = await route.fetch();
            await sleep(1_000);
            events.push('save answered');
            await route.fulfill({ response });
        });

        await openEditor(page, created.id);
        await titleField(page).fill('Workshops and classes');
        await page.getByRole('button', { name: 'Put on the site' }).click();

        await expect(
            page.getByText('On the site', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Save changes' }),
        ).toBeVisible();

        const stored = await storedPage(request, created.id);
        expect(stored.status).toBe('published');
        expect(stored.title).toBe('Workshops and classes');
        expect(events.indexOf('publish sent')).toBeGreaterThan(
            events.indexOf('save answered'),
        );
    });

    test('Put on the site refuses a page without a title and says why beside the field', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'No title'),
            body: '<p>Words, so only the title is missing.</p>',
        });

        await openEditor(page, created.id);
        await titleField(page).fill('');
        await expect
            .poll(async () => (await storedPage(request, created.id)).title)
            .toBe('');

        await page.getByRole('button', { name: 'Put on the site' }).click();

        // Beside the field (and also listed with the refusal, as a link).
        await expect(titleField(page)).toHaveAccessibleDescription(
            /Give the page a title\./,
        );
        await expect(
            page.getByText("The page can't go on the site yet."),
        ).toBeVisible();
        expect((await storedPage(request, created.id)).status).toBe('draft');
    });
});

test.describe('two tabs on one page', () => {
    async function twoTabsWithAConflict(
        page: import('@playwright/test').Page,
        request: import('@playwright/test').APIRequestContext,
        testInfo: import('@playwright/test').TestInfo,
    ) {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Two tabs'),
        });
        const second = await page.context().newPage();

        await openEditor(page, created.id);
        await openEditor(second, created.id);

        await titleField(page).fill('Written in the first tab');
        await expect
            .poll(async () => (await storedPage(request, created.id)).title)
            .toBe('Written in the first tab');

        await titleField(second).fill('Written in the second tab');

        const dialog = second.getByRole('alertdialog', {
            name: 'This page was changed somewhere else.',
        });
        await expect(dialog).toBeVisible();
        await expect(saveState(second)).toHaveAttribute(
            'data-status',
            'failed',
        );

        // Nothing was overwritten.
        expect((await storedPage(request, created.id)).title).toBe(
            'Written in the first tab',
        );

        return { created, second, dialog };
    }

    test('Show me the latest takes the other version and sets hers aside, with Undo', async ({
        page,
        request,
    }, testInfo) => {
        const { created, second, dialog } = await twoTabsWithAConflict(
            page,
            request,
            testInfo,
        );

        await expect(
            dialog.getByRole('button', { name: 'Show me the latest' }),
        ).toBeFocused();
        await dialog
            .getByRole('button', { name: 'Show me the latest' })
            .click();

        await expect(dialog).toBeHidden();
        await expect(titleField(second)).toHaveValue(
            'Written in the first tab',
        );
        await expect(saveState(second)).toHaveAttribute('data-status', 'saved');
        await expect(
            second.getByRole('button', { name: 'Bring mine back' }),
        ).toBeVisible();
        await sleep(1_200);
        expect((await storedPage(request, created.id)).title).toBe(
            'Written in the first tab',
        );
    });

    test('Keep my version saves hers over the other, on purpose', async ({
        page,
        request,
    }, testInfo) => {
        const { created, second, dialog } = await twoTabsWithAConflict(
            page,
            request,
            testInfo,
        );

        await dialog.getByRole('button', { name: 'Keep my version' }).click();

        await expect(dialog).toBeHidden();
        await expect(titleField(second)).toHaveValue(
            'Written in the second tab',
        );
        await expect
            .poll(async () => (await storedPage(request, created.id)).title)
            .toBe('Written in the second tab');
        await expect(saveState(second)).toHaveAttribute('data-status', 'saved');
    });
});

test.describe('recovery data', () => {
    test('after a reload with the connection cut, her changes are offered back and Restore saves them', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Restore'),
        });
        page.on('dialog', (dialog) => void dialog.accept());

        await openEditor(page, created.id);
        await page.route(saveUrlPattern(created.id), (route) =>
            route.abort('internetdisconnected'),
        );
        await titleField(page).fill('Words that could not be saved');
        await expect(saveState(page)).toContainText('Not saved yet');

        await page.reload();

        const offer = page.getByRole('alertdialog', {
            name: /^You have changes from \d{1,2}:\d{2} (am|pm) that weren't saved\.$/,
        });
        await expect(offer).toBeVisible();
        await expect(
            offer.getByRole('button', { name: 'Restore them' }),
        ).toBeFocused();
        // Not applied until she chooses.
        await expect(titleField(page)).toHaveValue(created.title);

        await page.unroute(saveUrlPattern(created.id));
        await offer.getByRole('button', { name: 'Restore them' }).click();

        await expect(titleField(page)).toHaveValue(
            'Words that could not be saved',
        );
        await expect
            .poll(async () => (await storedPage(request, created.id)).title)
            .toBe('Words that could not be saved');
        await expect.poll(() => recoveryKeys(page)).toEqual([]);
    });

    test('Discard forgets them, and they are not offered again', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Discard recovery'),
        });
        page.on('dialog', (dialog) => void dialog.accept());

        await openEditor(page, created.id);
        await page.route(saveUrlPattern(created.id), (route) =>
            route.abort('internetdisconnected'),
        );
        await introField(page).fill('An introduction I changed my mind about');
        await expect(saveState(page)).toContainText('Not saved yet');
        await page.reload();
        await page.unroute(saveUrlPattern(created.id));

        const offer = page.getByRole('alertdialog');
        await offer.getByRole('button', { name: 'Discard' }).click();

        await expect(offer).toBeHidden();
        await expect(introField(page)).toHaveValue(created.intro ?? '');
        expect(await recoveryKeys(page)).toEqual([]);

        await page.reload();
        await expect(titleField(page)).toBeVisible();
        await expect(page.getByRole('alertdialog')).toHaveCount(0);
        expect((await storedPage(request, created.id)).lock_version).toBe(
            created.lock_version,
        );
    });

    test('changes older than the stored page come with a warning, Discard first, and are not applied by themselves', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Older'),
        });
        page.on('dialog', (dialog) => void dialog.accept());

        await openEditor(page, created.id);
        await page.route(saveUrlPattern(created.id), (route) =>
            route.abort('internetdisconnected'),
        );
        await titleField(page).fill('My older unsaved words');
        await expect(saveState(page)).toContainText('Not saved yet');

        await changePageElsewhere(request, created.id, {
            title: 'Saved later, somewhere else',
        });
        await page.reload();
        await page.unroute(saveUrlPattern(created.id));

        const offer = page.getByRole('alertdialog');
        await expect(offer).toContainText(
            'This page has been saved since then',
        );
        await expect(
            offer.getByRole('button', { name: 'Discard' }),
        ).toBeFocused();
        await expect(titleField(page)).toHaveValue(
            'Saved later, somewhere else',
        );

        await offer.getByRole('button', { name: 'Discard' }).click();
        await expect(titleField(page)).toHaveValue(
            'Saved later, somewhere else',
        );
        await sleep(1_200);
        expect((await storedPage(request, created.id)).title).toBe(
            'Saved later, somewhere else',
        );
    });

    test('another person signed in to the same browser never sees it', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Whose'),
        });

        await openEditor(page, created.id);
        await page.route(saveUrlPattern(created.id), (route) =>
            route.abort('internetdisconnected'),
        );
        await titleField(page).fill("The editor's unsaved words");
        await expect.poll(() => recoveryKeys(page)).toHaveLength(1);
        const kept = await page.evaluate(() =>
            Object.entries(window.localStorage).filter(([key]) =>
                key.startsWith('studio-recovery:'),
            ),
        );

        // The same browser storage, another person signed in.
        const other = await newSignedInContext(browser, 'administrator');
        const otherPage = await other.newPage();
        await otherPage.goto('/studio');
        await otherPage.evaluate((entries) => {
            for (const [key, value] of entries) {
                window.localStorage.setItem(key, value);
            }
        }, kept);

        await openEditor(otherPage, created.id);
        await sleep(500);
        await expect(otherPage.getByRole('alertdialog')).toHaveCount(0);
        await expect(titleField(otherPage)).toHaveValue(created.title);
        // The editor's copy is untouched, still waiting for the editor.
        expect(await recoveryKeys(otherPage)).toEqual([kept[0][0]]);
        await other.close();
    });

    test('signing out removes that person’s recovery data', async ({
        browser,
        request,
    }, testInfo) => {
        // A person of its own, signed in through the form (auth.ts).
        const { context, page } = await signedInPerson(browser, request);
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Sign out'),
        });

        await openEditor(page, created.id);
        await page.route(saveUrlPattern(created.id), (route) =>
            route.abort('internetdisconnected'),
        );
        await titleField(page).fill('Unsaved, then signed out');
        await expect.poll(() => recoveryKeys(page)).toHaveLength(1);

        await page
            .getByRole('navigation', { name: 'Studio' })
            .getByRole('link', { name: 'Pages', exact: true })
            .click();
        const leave = page.getByRole('alertdialog');
        await expect(leave).toContainText(
            "Your latest changes aren't saved yet.",
        );
        await leave.getByRole('button', { name: 'Leave anyway' }).click();
        await expect(page).toHaveURL(/\/studio\/pages$/);
        expect(await recoveryKeys(page)).toHaveLength(1);

        await page
            .getByRole('navigation', { name: 'Studio' })
            .getByRole('button', { name: 'Sign out' })
            .click();
        await expect(page).not.toHaveURL(/\/studio/);
        expect(await recoveryKeys(page)).toEqual([]);
        await context.close();
    });

    test('recovery data older than seven days is swept away unseen', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Swept'),
        });
        const day = 24 * 60 * 60 * 1000;

        await page.goto('/studio');
        const userId = await page.evaluate(async () => {
            const response = await fetch('/studio/session', {
                headers: { Accept: 'application/json' },
            });

            return ((await response.json()) as { user_id: number }).user_id;
        });
        const expiredKey = `studio-recovery:v1:${userId}:page:${created.id}`;
        const freshKey = `studio-recovery:v1:${userId}:page:${created.id + 1_000_000}`;
        const othersExpiredKey = `studio-recovery:v1:${userId + 1_000}:page:${created.id}`;

        await page.evaluate(
            ({ keys, day }) => {
                const entry = (age: number) =>
                    JSON.stringify({
                        values: { title: 'Old words', intro: '' },
                        baseVersion: 0,
                        changedAt: Date.now() - age,
                        tab: 'another-tab',
                    });
                window.localStorage.setItem(keys[0], entry(8 * day));
                window.localStorage.setItem(keys[1], entry(1 * day));
                window.localStorage.setItem(keys[2], entry(9 * day));
            },
            { keys: [expiredKey, freshKey, othersExpiredKey], day },
        );

        await openEditor(page, created.id);
        await sleep(300);
        await expect(page.getByRole('alertdialog')).toHaveCount(0);
        await expect(titleField(page)).toHaveValue(created.title);
        expect(await recoveryKeys(page)).toEqual([freshKey]);

        await page.evaluate(
            (key) => window.localStorage.removeItem(key),
            freshKey,
        );
    });
});

test.describe('a page on the site waits for Save', () => {
    test('changes are held, Discard leaves the stored page byte for byte as it was, and Save changes stores them', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Published'),
            intro: 'The introduction on the site',
            status: 'published',
        });
        const before = await storedPage(request, created.id);
        let saves = 0;
        page.on('request', (r) => {
            if (isSave(created.id, r.method(), r.url())) {
                saves++;
            }
        });

        await openEditor(page, created.id);
        await titleField(page).fill('A change I will not keep');
        await introField(page).fill('Another change');

        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
        await expect(saveState(page)).toContainText(
            "Your changes aren't on the site until you save them.",
        );
        await sleep(1_500);
        expect(saves).toBe(0);

        await page.getByRole('button', { name: 'Discard changes' }).click();
        await expect(titleField(page)).toHaveValue(created.title);
        await expect(introField(page)).toHaveValue(
            'The introduction on the site',
        );
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        expect(await storedPage(request, created.id)).toEqual(before);
        expect(saves).toBe(0);

        await page.reload();
        await expect(titleField(page)).toHaveValue(created.title);
        await expect(page.getByRole('alertdialog')).toHaveCount(0);

        await titleField(page).fill('A change I keep');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        const after = await storedPage(request, created.id);
        expect(after.title).toBe('A change I keep');
        expect(after.status).toBe('published');
        expect(saves).toBe(1);
    });

    test('a published page cannot be saved without a title, and nothing is stored', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Needs a title'),
            status: 'published',
        });
        const before = await storedPage(request, created.id);

        await openEditor(page, created.id);
        await titleField(page).fill('');
        await introField(page).fill('A new introduction');
        await page.getByRole('button', { name: 'Save changes' }).click();

        await expect(page.getByText('Give the page a title.')).toBeVisible();
        await expect(introField(page)).toHaveValue('A new introduction');
        expect(await storedPage(request, created.id)).toEqual(before);
    });

    test('leaving with changes asks first: through a link, the browser’s Back and closing the tab', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Leaving'),
            status: 'published',
        });
        const before = await storedPage(request, created.id);

        // Arrive from the list, so Back has somewhere to go.
        await page.goto('/studio/pages');
        await page.getByRole('link', { name: created.title }).click();
        await expect(titleField(page)).toBeVisible();
        await titleField(page).fill('Changed my mind');

        // A link.
        await page.getByRole('link', { name: 'All pages' }).click();
        const leave = page.getByRole('alertdialog', {
            name: 'Leave without saving your changes?',
        });
        await expect(leave).toBeVisible();
        await expect(
            leave.getByRole('button', { name: 'Stay on this page' }),
        ).toBeFocused();
        await leave.getByRole('button', { name: 'Stay on this page' }).click();
        await expect(page).toHaveURL(new RegExp(editUrl(created.id)));
        await expect(titleField(page)).toHaveValue('Changed my mind');

        // The browser's Back.
        await page.evaluate(() => window.history.back());
        await expect(leave).toBeVisible();
        await expect(page).toHaveURL(new RegExp(editUrl(created.id)));
        await leave.getByRole('button', { name: 'Stay on this page' }).click();
        await expect(titleField(page)).toHaveValue('Changed my mind');

        // Closing the tab: the browser asks its own question.
        const asked = page.waitForEvent('dialog');
        await page.close({ runBeforeUnload: true });
        const question = await asked;
        expect(question.type()).toBe('beforeunload');
        await question.dismiss();
        await expect(titleField(page)).toHaveValue('Changed my mind');

        // Back again, and this time discard.
        await page.evaluate(() => window.history.back());
        await leave.getByRole('button', { name: 'Discard changes' }).click();
        await expect(page).toHaveURL(/\/studio\/pages$/);
        expect(await storedPage(request, created.id)).toEqual(before);
    });
});

test.describe('leaving a draft', () => {
    test('a link saves first, then goes', async ({
        page,
        request,
    }, testInfo) => {
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Leave draft'),
        });

        await openEditor(page, created.id);
        await titleField(page).fill('Saved on the way out');
        await page.getByRole('link', { name: 'All pages' }).click();

        await expect(page).toHaveURL(/\/studio\/pages$/);
        expect((await storedPage(request, created.id)).title).toBe(
            'Saved on the way out',
        );
    });
});

test.describe('the session expires', () => {
    test('she signs in again in a new tab and the waiting save goes through, nothing lost', async ({
        browser,
        request,
    }, testInfo) => {
        const { context, page, person } = await signedInPerson(
            browser,
            request,
        );
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Expired'),
        });

        await openEditor(page, created.id);
        // The session ends (in this browser only).
        const notice = await endSessionAndType(context, page, {
            title: 'Typed after the session ended',
            intro: 'Still typing while signed out',
        });

        const opened = context.waitForEvent('page');
        await notice.getByRole('button', { name: 'Sign in again' }).click();
        const signIn = await opened;
        const closed = signIn.waitForEvent('close');
        await signInThere(signIn, person);
        await answerTwoFactorChallenge(signIn, person.totpSecret ?? '');
        await closed;

        await expect(notice).toBeHidden();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        await expect(titleField(page)).toHaveValue(
            'Typed after the session ended',
        );
        const stored = await storedPage(request, created.id);
        expect(stored.title).toBe('Typed after the session ended');
        expect(stored.intro).toBe('Still typing while signed out');
        await context.close();
    });
    test('when the browser blocks the new tab, a link opens the sign-in page and the save goes through', async ({
        browser,
        request,
    }, testInfo) => {
        const { context, page, person } = await signedInPerson(
            browser,
            request,
        );
        // The browser's pop-up blocker: window.open gives no window.
        await page.addInitScript(() => {
            window.open = () => null;
        });
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Blocked'),
        });

        await openEditor(page, created.id);
        const notice = await endSessionAndType(context, page, {
            title: 'Typed while the new tab was blocked',
            intro: 'Still here after signing in by the link',
        });

        await notice.getByRole('button', { name: 'Sign in again' }).click();
        const link = notice.getByRole('link', {
            name: 'Open the sign-in page',
        });
        await expect(link).toBeVisible();
        await expect(notice).toContainText(
            'Your browser did not open the sign-in page.',
        );
        await expect(notice).toContainText(
            'Sign in there, then come back to this tab.',
        );
        await expect(link).toHaveAttribute('target', '_blank');
        await expect(link).toHaveAttribute('rel', 'noopener');

        const opened = context.waitForEvent('page');
        await link.click();
        const signIn = await opened;
        await expect(signIn).toHaveURL(/\/login$/);
        await signInThere(signIn, person);
        await answerTwoFactorChallenge(signIn, person.totpSecret ?? '');

        await expect(notice).toBeHidden();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        await expect(titleField(page)).toHaveValue(
            'Typed while the new tab was blocked',
        );
        await expect(introField(page)).toHaveValue(
            'Still here after signing in by the link',
        );
        const stored = await storedPage(request, created.id);
        expect(stored.title).toBe('Typed while the new tab was blocked');
        expect(stored.intro).toBe('Still here after signing in by the link');
        await context.close();
    });

    test('closing the new tab without signing in keeps everything waiting, and she can try again (trusted device: password only)', async ({
        browser,
        request,
        browserName,
    }, testInfo) => {
        test.skip(
            browserName === 'webkit',
            'the cookie that marks a trusted device is Secure, and WebKit keeps a Secure cookie only over HTTPS (Chromium and Firefox also keep it for http://localhost, where these tests run); needs real Safari on an HTTPS site',
        );
        // She trusted this browser, so signing in again asks only for her
        // password (D-098).
        const { context, page, person } = await signedInPerson(
            browser,
            request,
            { trust: true },
        );
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Closed tab'),
        });

        await openEditor(page, created.id);
        const notice = await endSessionAndType(context, page, {
            title: 'Typed before closing the tab',
            intro: 'Not lost when the tab was closed',
        });

        let opened = context.waitForEvent('page');
        await notice.getByRole('button', { name: 'Sign in again' }).click();
        const first = await opened;
        await expect(first).toHaveURL(/\/login$/);
        await first.close();

        // Back in her tab: still waiting, nothing sent, nothing lost.
        await page.bringToFront();
        await page.evaluate(() => window.dispatchEvent(new Event('focus')));
        await expect(notice).toBeVisible();
        await expect(
            notice.getByRole('button', { name: 'Sign in again' }),
        ).toBeVisible();
        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
        await expect(titleField(page)).toHaveValue(
            'Typed before closing the tab',
        );
        await expect(introField(page)).toHaveValue(
            'Not lost when the tab was closed',
        );
        expect((await storedPage(request, created.id)).title).toBe(
            created.title,
        );
        expect(await recoveryKeys(page)).toEqual([
            `studio-recovery:v1:${person.id}:page:${created.id}`,
        ]);

        // Again, this time signing in: her password, and no code.
        opened = context.waitForEvent('page');
        await notice.getByRole('button', { name: 'Sign in again' }).click();
        const second = await opened;
        const visited: string[] = [];
        second.on('framenavigated', (frame) => {
            if (frame === second.mainFrame()) {
                visited.push(new URL(frame.url()).pathname);
            }
        });
        const closed = second.waitForEvent('close');
        await signInThere(second, person);
        await closed;

        expect(visited).not.toContain('/two-factor-challenge');
        await expect(notice).toBeHidden();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        const stored = await storedPage(request, created.id);
        expect(stored.title).toBe('Typed before closing the tab');
        expect(stored.intro).toBe('Not lost when the tab was closed');
        await expect.poll(() => recoveryKeys(page)).toEqual([]);
        await context.close();
    });

    test('someone else signing in in the new tab saves nothing under their name; she signs in as herself and it saves', async ({
        browser,
        request,
    }, testInfo) => {
        const { context, page, person } = await signedInPerson(
            browser,
            request,
        );
        const other = await createPerson(request, {
            role: 'editor',
            name: 'Somebody Else Entirely',
        });
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Other person'),
        });

        await openEditor(page, created.id);
        const notice = await endSessionAndType(context, page, {
            title: 'Hers, not theirs',
            intro: 'Typed by the person who opened the editor',
        });

        // Every save answered from now on, by status.
        const answered: number[] = [];
        page.on('response', (response) => {
            if (
                isSave(created.id, response.request().method(), response.url())
            ) {
                answered.push(response.status());
            }
        });

        const opened = context.waitForEvent('page');
        await notice.getByRole('button', { name: 'Sign in again' }).click();
        const signIn = await opened;
        await signInThere(signIn, other);
        await answerTwoFactorChallenge(signIn, other.totpSecret ?? '');

        // The new tab stays, and says who is signed in there.
        await expect(signIn).toHaveURL(/\/studio\/signed-in-again/);
        await expect(
            signIn.getByText(/This browser is now signed in as/),
        ).toContainText('Somebody Else Entirely');

        // Her tab: someone else is signed in, nothing is saved.
        const otherNotice = page.getByRole('alert').filter({
            hasText: 'Someone else is now signed in',
        });
        await page.bringToFront();
        await page.evaluate(() => window.dispatchEvent(new Event('focus')));
        await expect(otherNotice).toBeVisible();
        await introField(page).fill('Still typing while someone else is in');
        await sleep(1_500);
        expect(answered.filter((status) => status < 300)).toEqual([]);
        await expect(saveState(page)).toHaveAttribute('data-status', 'failed');
        await expect(saveState(page)).toContainText(
            'Someone else is signed in.',
        );
        const untouched = await storedPage(request, created.id);
        expect(untouched.title).toBe(created.title);
        expect(untouched.lock_version).toBe(created.lock_version);
        // Kept for her, under her own name only.
        expect(await recoveryKeys(page)).toEqual([
            `studio-recovery:v1:${person.id}:page:${created.id}`,
        ]);

        // In the other tab: sign that person out, and sign in as herself.
        await signIn.bringToFront();
        await signIn
            .getByRole('button', { name: 'Sign out, then sign in again' })
            .click();
        await expect(signIn).toHaveURL(/\/login$/);
        await signInThere(signIn, person);
        await answerTwoFactorChallenge(signIn, person.totpSecret ?? '');

        await expect(otherNotice).toBeHidden();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        await expect(titleField(page)).toHaveValue('Hers, not theirs');
        const stored = await storedPage(request, created.id);
        expect(stored.title).toBe('Hers, not theirs');
        expect(stored.intro).toBe('Still typing while someone else is in');
        await context.close();
    });
});

/**
 * A person of the test's own, signed in through the real form in a browser
 * of their own: signing in again must not touch the shared sessions, and
 * the sign-in form allows five tries a minute per address.
 */
async function signedInPerson(
    browser: Browser,
    request: APIRequestContext,
    { trust = false }: { trust?: boolean } = {},
): Promise<{ context: BrowserContext; page: Page; person: Person }> {
    const person = await createPerson(request, {
        role: 'editor',
        name: 'Signing In Again',
    });
    const context = await browser.newContext({
        storageState: { cookies: [], origins: [] },
    });
    const page = await context.newPage();

    await submitSignInFor(page, person);
    await answerTwoFactorChallenge(page, person.totpSecret ?? '', { trust });
    await expect(page).toHaveURL(/\/studio$/);

    return { context, page, person };
}

/**
 * Ends the session in this browser, types into both fields, and returns the
 * notice that asks her to sign in again.
 */
async function endSessionAndType(
    context: BrowserContext,
    page: Page,
    words: { title: string; intro: string },
) {
    await context.clearCookies({ name: 'cornelia_e2e_session' });
    await titleField(page).fill(words.title);
    const notice = page.getByRole('alert').filter({
        hasText: 'You were signed out',
    });
    await expect(notice).toBeVisible();
    await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
    await introField(page).fill(words.intro);

    return notice;
}

/** Fills in and sends the sign-in form already open in this tab. */
async function signInThere(tab: Page, person: Person): Promise<void> {
    await expect(tab).toHaveURL(/\/login$/);
    await tab.getByLabel('Email address').fill(person.email);
    await tab.getByLabel('Password', { exact: true }).fill(password);
    await tab.getByRole('button', { name: 'Sign in', exact: true }).click();
}

/** The save_id and introduction a save request carried. */
function sentBody(sent: Request): { saveId: string; intro: unknown } {
    const body = sent.postDataJSON() as {
        save_id: string;
        values: { intro?: unknown };
    };

    return { saveId: body.save_id, intro: body.values.intro };
}
