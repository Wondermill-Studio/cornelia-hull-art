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
