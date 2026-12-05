const EMAIL = /^[^\s@/]+@[^\s@/]+\.[^\s@/]+$/;
const OTHER_SCHEME = /^[a-z][a-z0-9+.-]*:(?!\d+(?:[/?#]|$))/i;

function isHttpUrl(value: string): boolean {
    try {
        const url = new URL(value);

        return (
            (url.protocol === 'http:' || url.protocol === 'https:') &&
            url.hostname.includes('.')
        );
    } catch {
        return false;
    }
}

/**
 * Turns what a person typed into a safe link target, or null if it is not
 * acceptable. Only http, https and mailto are allowed. Friendly shortcuts:
 * "example.com" becomes "https://example.com", "me@example.com" becomes
 * "mailto:me@example.com".
 */
export function normalizeLinkUrl(input: string): string | null {
    const value = input.trim();

    if (value === '' || /\s/.test(value) || /^[/\\]/.test(value)) {
        return null;
    }

    if (/^mailto:/i.test(value)) {
        return EMAIL.test(value.slice(7).split('?')[0]) ? value : null;
    }

    if (EMAIL.test(value)) {
        return `mailto:${value}`;
    }

    if (/^https?:\/\//i.test(value)) {
        return isHttpUrl(value) ? value : null;
    }

    if (OTHER_SCHEME.test(value)) {
        return null;
    }

    const candidate = `https://${value}`;

    return isHttpUrl(candidate) ? candidate : null;
}

/**
 * Whether an href found in stored content may stay a link when loaded. Same
 * rules as `normalizeLinkUrl` (without the friendly shortcuts), plus
 * site-relative paths and fragments that older content might contain.
 */
export function isAllowedLinkHref(href: string): boolean {
    const value = href.trim();

    if (/^\/(?![/\\])/.test(value) || value.startsWith('#')) {
        return true;
    }

    return (
        /^(https?:\/\/|mailto:)/i.test(value) &&
        normalizeLinkUrl(value) === value
    );
}
