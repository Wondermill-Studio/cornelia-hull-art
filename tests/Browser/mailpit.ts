import { expect } from '@playwright/test';

/**
 * The browser-testing instance's own mail catcher (compose.yaml, e2e-mail):
 * every email the instance sends lands there, never in a real inbox. Its API
 * is reachable only from inside the browser container, at E2E_MAILPIT_URL.
 *
 * Links read from an email carry a token. Return them to the test only;
 * never print them, and keep traces and screenshots off in a test that
 * opens one.
 */
const base = process.env.E2E_MAILPIT_URL ?? 'http://127.0.0.1:8026';

type Summary = { ID: string; Subject: string; Created: string };

/** An email as Mailpit holds it: the parts the tests read. */
export type Email = {
    Subject: string;
    Text: string;
    ReplyTo: { Name: string; Address: string }[] | null;
};

async function messagesTo(address: string): Promise<Summary[]> {
    const query = encodeURIComponent(`to:"${address}"`);
    const response = await fetch(`${base}/api/v1/search?query=${query}`);

    if (!response.ok) {
        throw new Error(`Mailpit search failed: ${response.status}`);
    }

    const body = (await response.json()) as { messages: Summary[] | null };

    return body.messages ?? [];
}

/**
 * The newest email to the address whose subject matches, waiting for it to
 * arrive (mail is sent by the queue worker). Returns its plain text.
 */
export async function latestEmailTo(
    address: string,
    subject: RegExp,
    options: { after?: number } = {},
): Promise<string> {
    return (await latestMessageTo(address, subject, options)).Text;
}

/** As latestEmailTo, with who a reply goes to as well as the text. */
export async function latestMessageTo(
    address: string,
    subject: RegExp,
    { after = 0, containing }: { after?: number; containing?: string } = {},
): Promise<Email> {
    let found: Email | undefined;

    await expect
        .poll(
            async () => {
                const newestFirst = (await messagesTo(address))
                    .filter((message) => subject.test(message.Subject))
                    .filter((message) => Date.parse(message.Created) >= after)
                    .sort(
                        (a, b) => Date.parse(b.Created) - Date.parse(a.Created),
                    );

                // Other tests' emails can go to the same address (a shared
                // setting, say): `containing` picks this test's own.
                for (const summary of newestFirst) {
                    const response = await fetch(
                        `${base}/api/v1/message/${summary.ID}`,
                    );
                    const email = (await response.json()) as Email;

                    if (
                        containing === undefined ||
                        email.Text.includes(containing)
                    ) {
                        found = email;

                        return true;
                    }
                }

                return false;
            },
            {
                message: `an email to ${address} about ${subject}`,
                timeout: 30_000,
            },
        )
        .toBe(true);

    return found!;
}

/**
 * The path (and token) of the first link in the email that goes to `path`
 * on the site, e.g. "/invitation/" or "/set-up/". Only the path is returned,
 * so the test opens it on the instance it is testing.
 */
export function linkIn(text: string, path: string): string {
    const match = text
        .match(/https?:\/\/[^\s<>()\]]+/g)
        ?.find((url) => new URL(url).pathname.startsWith(path));

    if (match === undefined) {
        throw new Error(`No link to ${path} in the email.`);
    }

    return new URL(match).pathname;
}
