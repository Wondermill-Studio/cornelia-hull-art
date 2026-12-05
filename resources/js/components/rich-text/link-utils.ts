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

/**
 * Whether a picture address may stay in the content. Same rule as
 * `App\Support\RichText`: https, or a path on this site. Pictures from
 * plain http addresses or embedded as data (base64) are dropped when pasted
 * or loaded, rather than appearing in the editor and vanishing on save.
 */
export function isAllowedImageSrc(src: string): boolean {
    const value = src.trim();

    if (/^https:\/\//i.test(value)) {
        return true;
    }

    // Relative, but not scheme-relative ("//host") and without a scheme.
    return (
        value !== '' &&
        !/^[\s/\\]{2}/.test(value) &&
        !/^[a-z][a-z0-9+.-]*:/i.test(value)
    );
}
