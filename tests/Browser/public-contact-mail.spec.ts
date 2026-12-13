import { expect } from '@playwright/test';
import { fields, sendUntilTaken, thanks, visitor } from './contact-support';
import { latestMessageTo } from './mailpit';
import { test } from './settings-lock';
import { watchForProblems } from './support';

/**
 * The email that tells the studio of a visitor's message (D-146). The
 * address it goes to is a site setting, shared by every test, so this test
 * holds the settings lock while it has one set; the settings are emptied
 * after it. One viewport: the email does not depend on the screen.
 */
test.use({ lockedProjects: ['public-desktop'] });

test('the studio is told by email, and a reply goes to the visitor', async ({
    page,
    request,
}, testInfo) => {
    test.skip(
        testInfo.project.name !== 'public-desktop',
        'one viewport is enough',
    );

    const problems = watchForProblems(page);
    const who = visitor(testInfo, 'Writer');
    const studio = `studio-${who.email}`;
    const set = await request.post('/e2e/fixtures/contact', {
        data: { email: studio },
    });
    expect(set.ok()).toBe(true);

    await page.goto('/contact');
    const form = fields(page);
    await form.name.fill(who.name);
    await form.email.fill(who.email);
    await form.message.fill(`${who.message}\n\n<b>Not bold</b> *nor this*`);
    await sendUntilTaken(page);
    await expect(thanks(page)).toBeVisible();

    // While the address is set, other tests' messages are emailed to it
    // too: this test's own email is the one with its visitor's name.
    const email = await latestMessageTo(studio, /new message from a visitor/i, {
        containing: who.name,
    });

    expect(email.Text).toContain(who.name);
    expect(email.Text).toContain(who.email);
    expect(email.Text).toContain(who.message.split('\n')[0]);
    expect(email.Text).toContain('/studio/messages/');
    expect(email.ReplyTo?.map((to) => to.Address)).toEqual([who.email]);

    expect(problems).toEqual([]);
});
