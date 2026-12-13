import { router } from '@inertiajs/react';

/**
 * True when the server refused because her password was confirmed more than
 * fifteen minutes ago (D-088): Laravel answers 423 to a JSON request.
 */
export function needsFreshSignIn(error: unknown): boolean {
    if (typeof error !== 'object' || error === null) {
        return false;
    }

    const status =
        (error as { status?: unknown }).status ??
        (error as { response?: { status?: unknown } }).response?.status;

    return status === 423;
}

/**
 * Reloads this screen, which asks for her password first and then brings
 * her back here.
 */
export function askForPasswordAgain(): void {
    router.visit(window.location.pathname + window.location.search);
}

const dayFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
});

/** "4 March 2027", in the time of the laptop she is using. */
export function friendlyDay(value: string): string {
    return dayFormat.format(new Date(value));
}

/**
 * A name for this browser, such as "Chrome on Mac", to suggest for a passkey.
 */
export function thisBrowserName(): string {
    const ua = navigator.userAgent;

    const browser = [
        { pattern: /Edg|Edge/, name: 'Edge' },
        { pattern: /OPR|Opera|OPiOS/, name: 'Opera' },
        { pattern: /Firefox|FxiOS/, name: 'Firefox' },
        { pattern: /Chrome|CriOS/, name: 'Chrome' },
        { pattern: /Safari/, name: 'Safari' },
    ].find(({ pattern }) => pattern.test(ua))?.name;

    const os = [
        { pattern: /iPhone/, name: 'iPhone' },
        { pattern: /iPad|Macintosh(?=.*Mobile)/, name: 'iPad' },
        { pattern: /Android/, name: 'Android' },
        { pattern: /Mac/, name: 'Mac' },
        { pattern: /Windows/, name: 'Windows' },
        { pattern: /Linux|X11/, name: 'Linux' },
    ].find(({ pattern }) => pattern.test(ua))?.name;

    return [browser, os].filter(Boolean).join(' on ') || 'This computer';
}

/**
 * What a new password needs, in words, from the rules the server sends
 * for the browser (Laravel's Password::toPasswordRulesString(), such as
 * "minlength: 12; required: lower; required: upper; required: digit;
 * required: special;"). The server still checks; this only says up front
 * what it will ask for, so she is not told one rule at a time.
 */
export function passwordHint(rules: string): string {
    const parts = rules
        .split(';')
        .map((part) => part.trim())
        .filter(Boolean);
    const length = parts
        .find((part) => part.startsWith('minlength:'))
        ?.split(':')[1]
        ?.trim();
    const required = new Set(
        parts
            .filter((part) => part.startsWith('required:'))
            .map((part) => part.split(':')[1]?.trim()),
    );

    const needs = [
        required.has('upper') && 'a capital letter',
        required.has('lower') &&
            (required.has('upper') ? 'a small letter' : 'a letter'),
        required.has('digit') && 'a number',
        required.has('special') && 'a sign such as ! ? # or %',
    ].filter((need): need is string => Boolean(need));

    const start = length
        ? `Use at least ${length} characters`
        : 'Use a long password';

    if (needs.length === 0) {
        return `${start}.`;
    }

    const list =
        needs.length === 1
            ? needs[0]
            : `${needs.slice(0, -1).join(', ')} and ${needs[needs.length - 1]}`;

    return `${start}, with ${list}.`;
}

type PasskeyProblem = { name: string; message: string; status?: number };

/**
 * A passkey that did not work, in her words. The browser's and the
 * package's own messages ("The passkey operation was cancelled.", "Request
 * failed with status 500") are not shown; the server's refusals are, since
 * they are already written for her (lang/en.json).
 *
 * `when` is what she was doing: signing in, confirming it is her, or
 * making a passkey.
 */
export function passkeyProblemInWords(
    problem: PasskeyProblem | null,
    when: 'sign-in' | 'confirm' | 'make',
): string | null {
    if (problem === null) {
        return null;
    }

    switch (problem.name) {
        case 'UserCancelledError':
            return when === 'make'
                ? 'No passkey was made. The window may have been closed, or it waited too long. Press the button to try again.'
                : 'The passkey was not used. The window may have been closed, or this computer may not have a passkey for the studio. Try again, or use your password.';
        case 'PasskeyExistsError':
            return 'This computer already has a passkey for the studio, so you do not need another one here.';
        case 'NotSupportedError':
            return 'This browser cannot use passkeys. Use your password instead.';
        case 'ServerError':
            if (problem.status === 422) {
                return problem.message.replace(
                    / \(and \d+ more errors?\)$/,
                    '',
                );
            }

            // Her password is asked for again (askForPasswordAgain).
            if (problem.status === 423) {
                return null;
            }

            if (problem.status === 429) {
                return 'Too many tries. Please wait a minute, then try again.';
            }

            break;
    }

    return when === 'make'
        ? 'The passkey could not be made. Please try again.'
        : 'The passkey did not work. Please try again, or use your password.';
}
