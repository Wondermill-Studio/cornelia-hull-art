import { test as teardown } from '@playwright/test';
import { closeShop } from './shop-support';

/** Closes the shop again once its tests are done (project shop-closed). */
teardown('close the shop', async ({ request }) => {
    await closeShop(request);
});
