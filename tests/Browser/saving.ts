import type { APIRequestContext, Page, TestInfo } from '@playwright/test';
import { expect } from '@playwright/test';

/**
 * Helpers for the save mechanism's browser tests (autosave.spec.ts).
 *
 * Pages are made and read through the browser-testing instance's fixture
 * routes (App\Testing\BrowserFixturesController), which exist only there.
 * Each test makes its own page under a name of its own, so tests can run in
 * parallel and be repeated.
 */

export type StoredPage = {
    id: number;
    title: string;
    intro: string | null;
    body: string | null;
    meta_description: string | null;
    slug: string | null;
    status: string;
    lock_version: number;
    last_save_id: string | null;
    updated_at: string;
    [column: string]: unknown;
};

export function uniqueTitle(testInfo: TestInfo, label: string): string {
    return `${label} ${testInfo.repeatEachIndex}-${testInfo.retry}-${Date.now().toString(36)}`;
}

export async function createPage(
    request: APIRequestContext,
    data: {
        title: string;
        intro?: string;
        /** Rich text. A page made on the site gets a sentence if none is given. */
        body?: string;
        meta_description?: string;
        status?: 'draft' | 'published';
    },
): Promise<StoredPage> {
    const response = await request.post('/e2e/fixtures/pages', { data });
    expect(response.status()).toBe(201);

    return (await response.json()) as StoredPage;
}

/** The page's row exactly as the database holds it. */
export async function storedPage(
    request: APIRequestContext,
    id: number,
): Promise<StoredPage> {
    const response = await request.get(`/e2e/fixtures/pages/${id}`);
    expect(response.ok()).toBe(true);

    return (await response.json()) as StoredPage;
}

/** Changes the page as someone else would, somewhere else. */
export async function changePageElsewhere(
    request: APIRequestContext,
    id: number,
    data: { title?: string; intro?: string; body?: string },
): Promise<StoredPage> {
    const response = await request.patch(`/e2e/fixtures/pages/${id}`, {
        data,
    });
    expect(response.ok()).toBe(true);

    return (await response.json()) as StoredPage;
}

export function editUrl(id: number): string {
    return `/studio/pages/${id}/edit`;
}

/** Matches the save endpoint of one page (PUT /studio/pages/{id}). */
export function saveUrlPattern(id: number): RegExp {
    return new RegExp(`/studio/pages/${id}$`);
}

export function isSave(id: number, method: string, url: string): boolean {
    return method === 'PUT' && saveUrlPattern(id).test(url);
}

export function saveState(page: Page) {
    return page.locator('[data-slot="save-state"]');
}

export function titleField(page: Page) {
    return page.getByLabel('Title');
}

export function introField(page: Page) {
    return page.getByLabel('Introduction');
}

export async function openEditor(page: Page, id: number): Promise<void> {
    await page.goto(editUrl(id));
    await expect(titleField(page)).toBeVisible();
}

/** Every key the studio keeps recovery data under in this browser. */
export async function recoveryKeys(page: Page): Promise<string[]> {
    return page.evaluate(() =>
        Object.keys(window.localStorage).filter((key) =>
            key.startsWith('studio-recovery:'),
        ),
    );
}

export function sleep(ms: number): Promise<void> {
    return new Promise((resolve) => setTimeout(resolve, ms));
}
