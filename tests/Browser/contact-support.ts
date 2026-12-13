import type { Page, TestInfo } from '@playwright/test';
import { expect } from '@playwright/test';

/**
 * The public Contact form in browser tests (public-contact*.spec.ts).
 * public.setup.ts puts the Contact page on the site once per run.
 */

/** A visitor of this test's own, so its message can be found again. */
export function visitor(testInfo: TestInfo, label = 'Visitor') {
    const mark = `${testInfo.project.name}-${testInfo.repeatEachIndex}-${testInfo.retry}-${Math.random().toString(36).slice(2, 8)}`;

    return {
        name: `${label} ${mark}`,
        email: `visitor-${mark}@example.test`,
        message: `A question from ${label} ${mark}.\nIs it still to be had?`,
    };
}

export function fields(page: Page) {
    return {
        name: page.getByLabel('Your name'),
        email: page.getByLabel('Your email address'),
        message: page.getByLabel('Your message'),
        send: page.getByRole('button', { name: 'Send message' }),
        alert: page.locator('main form [role="alert"]'),
    };
}

export function thanks(page: Page) {
    return page.getByRole('heading', {
        name: 'Thank you. Your message has been sent.',
    });
}

/**
 * Presses Send until the message is taken. The server asks a form that is
 * sent within a few seconds of its page being made to send again (a
 * person takes longer; a program does not), and a test types faster than
 * a person: the refusal keeps what was typed, so sending again is all it
 * takes. Anything else that keeps the message from being sent fails here.
 */
export async function sendUntilTaken(
    page: Page,
    press: () => Promise<void> = () => fields(page).send.click(),
): Promise<void> {
    const { alert, send } = fields(page);

    await expect(async () => {
        if (await thanks(page).isVisible()) {
            return;
        }

        await expect(send).toBeEnabled();
        const answered = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/contact',
        );
        await press();
        await answered;

        // The answer is a redirect back to the page: the thanks, or the
        // form again (its button reads "Sending…" until then) with the
        // one refusal this helper sends again after.
        await expect(thanks(page).or(send)).toBeVisible();

        if (!(await thanks(page).isVisible())) {
            await expect(alert).toHaveText(/That was very quick/);
        }

        await expect(thanks(page)).toBeVisible({ timeout: 250 });
    }).toPass({ timeout: 30_000 });
}

/** The number of page transitions played so far (resources/js/motion). */
export function transitionsPlayed(page: Page): Promise<number> {
    return page.evaluate(() =>
        Number(
            document.querySelector<HTMLElement>('[data-page-transitions]')
                ?.dataset.pageTransitions,
        ),
    );
}
