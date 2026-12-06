import type { FullConfig } from '@playwright/test';
import { chromium } from '@playwright/test';
import { roles, signedInAs, signInAs } from './auth';

/**
 * Runs once before every browser test run (also `--grep @gate` and the
 * screenshots): signs in once per role through the real form and keeps each
 * session for the tests that start signed in (see auth.ts). One sign-in per
 * role per run keeps well inside the sign-in form's limit of five a minute.
 */
export default async function globalSetup(config: FullConfig): Promise<void> {
    const baseURL = config.projects[0]?.use.baseURL;
    const browser = await chromium.launch();

    try {
        for (const role of roles) {
            const context = await browser.newContext({ baseURL });
            const page = await context.newPage();

            await signInAs(page, role);
            await context.storageState({ path: signedInAs(role) });
            await context.close();
        }
    } finally {
        await browser.close();
    }
}
