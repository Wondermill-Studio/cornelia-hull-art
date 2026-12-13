import { expect, test as setup } from '@playwright/test';
import { isPublic, loadSamples, sampleCount } from './public-samples';

/**
 * Puts the sample pieces of `demo:artwork` on the browser-testing instance
 * for the public pages' tests (playwright.config.ts, project
 * public-samples). Each photograph goes through the real conversion, so
 * this takes a minute or two.
 */
setup('load the sample pieces', async ({ request }) => {
    setup.setTimeout(360_000);

    const pieces = await loadSamples(request);

    expect(pieces).toHaveLength(sampleCount);
    expect(pieces.filter(isPublic).length).toBeGreaterThan(2 * 24);
});

/**
 * Puts the Contact page on the site, so the form exists for
 * public-contact.spec.ts. Once per run, before any public page's test, so
 * no test sees the navigation change under it.
 */
setup('put the Contact page on the site', async ({ request }) => {
    const response = await request.post('/e2e/fixtures/contact');

    expect(response.ok()).toBe(true);
});
