import { expect, test as setup } from '@playwright/test';
import { isPublic, loadSamples } from './public-samples';
import { openShop } from './shop-support';

/**
 * Opens the shop on the browser-testing instance for the shop's tests
 * (playwright.config.ts, project shop-open): after every other test, since
 * they expect the site as it is with the shop off.
 */
setup('open the shop', async ({ request }) => {
    setup.setTimeout(360_000);

    // The gallery the shop's tests look at has the sample pieces on it
    // (made already by public.setup.ts; asking again only reads them).
    expect(
        (await loadSamples(request)).filter(isPublic).length,
    ).toBeGreaterThan(0);

    await openShop(request);
});
