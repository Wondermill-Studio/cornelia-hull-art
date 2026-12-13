import { randomUUID } from 'node:crypto';
import {
    mkdirSync,
    readFileSync,
    rmSync,
    statSync,
    writeFileSync,
} from 'node:fs';
import { dirname } from 'node:path';
import type { APIResponse } from '@playwright/test';
import { test as base } from './auth';

/**
 * Site settings and the gallery's subjects are global: one set for the whole
 * site, shared by every test, and the suite runs in parallel (three viewports,
 * and repeats). A test that changes them takes this lock first, so two such
 * tests never run at once and each can rely on what it set. Nothing else in
 * the suite reads them: every test that needs a public page's theme asks for
 * it with ?theme=, which is not affected by the saved choice.
 *
 * The lock is a folder made with mkdir, which only one process can do at a
 * time; every worker of a run is on the same machine. A lock older than
 * STALE_AFTER is taken to be left by a crashed test and is broken. It is
 * longer than any test that takes the lock may run (their time limits are
 * 120 seconds at most), and a test releases only a lock it still holds, so
 * a lock broken in error cannot be released under its next holder.
 */
const lock = `storage/app/browser/runs/${process.env.E2E_RUN_ID ?? 'local'}/settings.lock`;
const STALE_AFTER = 150_000;
const GIVE_UP_AFTER = 300_000;

const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

/** Takes the lock and returns the token that shows this test holds it. */
async function acquire(): Promise<string> {
    mkdirSync(dirname(lock), { recursive: true });
    const started = Date.now();
    const token = randomUUID();

    for (;;) {
        try {
            mkdirSync(lock);
            writeFileSync(`${lock}/holder`, token);

            return token;
        } catch (error) {
            if ((error as NodeJS.ErrnoException).code !== 'EEXIST') {
                throw error;
            }
        }

        try {
            if (Date.now() - statSync(lock).mtimeMs > STALE_AFTER) {
                rmSync(lock, { recursive: true, force: true });
                continue;
            }
        } catch {
            // Released between the two calls: try again at once.
            continue;
        }

        if (Date.now() - started > GIVE_UP_AFTER) {
            throw new Error('Waited too long for the site settings lock.');
        }

        await sleep(150 + Math.random() * 150);
    }
}

function release(token: string): void {
    let holder: string | undefined;

    try {
        holder = readFileSync(`${lock}/holder`, 'utf8');
    } catch {
        // Gone already, or broken as stale and not yet written by another.
    }

    if (holder === token) {
        rmSync(lock, { recursive: true, force: true });
    }
}

/**
 * `test` for specs that change site settings or subjects: each test holds the
 * lock from before it starts until after it ends, then puts the settings back
 * (the test's own `finally` should not need to).
 */
export const test = base.extend<{
    settingsLock: void;
    /** The projects whose tests take the lock; the others do not touch the settings. */
    lockedProjects: string[];
}>({
    lockedProjects: [['desktop'], { option: true }],
    settingsLock: [
        async ({ request, lockedProjects }, use, testInfo) => {
            if (!lockedProjects.includes(testInfo.project.name)) {
                // Skipped or read-only here: nothing to protect.
                await use();

                return;
            }

            const token = await acquire();

            let reset: APIResponse | undefined;

            try {
                await use();
            } finally {
                try {
                    reset = await request.delete('/e2e/fixtures/settings');
                } finally {
                    release(token);
                }
            }

            if (!reset.ok()) {
                throw new Error(
                    `Could not put the site settings back (HTTP ${reset.status()}).`,
                );
            }
        },
        { auto: true, timeout: 330_000 },
    ],
});
