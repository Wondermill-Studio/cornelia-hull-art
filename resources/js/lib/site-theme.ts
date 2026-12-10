import type { SiteThemeOption } from '@/types';

/** Cookie name matching App\Support\Themes::COOKIE (unencrypted, same-site). */
export const SITE_THEME_COOKIE = 'site_theme';

/** Minimum interval between logo-click theme cycles (survives full reloads). */
export const THEME_CYCLE_COOLDOWN_MS = 1000;

const CYCLE_STORAGE_KEY = 'site_theme_cycle_at';

let inFlight = false;
let lastCycleAt = 0;

function readStoredCycleAt(): number {
    try {
        const raw = window.sessionStorage.getItem(CYCLE_STORAGE_KEY);
        const parsed = raw ? Number(raw) : 0;

        return Number.isFinite(parsed) ? parsed : 0;
    } catch {
        return 0;
    }
}

function writeStoredCycleAt(timestamp: number): void {
    try {
        window.sessionStorage.setItem(CYCLE_STORAGE_KEY, String(timestamp));
    } catch {
        // Private browsing or blocked storage: in-memory guard still applies.
    }
}

function writeThemeCookie(slug: string): void {
    const maxAge = 365 * 24 * 60 * 60;
    const secure = window.location.protocol === 'https:' ? ';Secure' : '';
    document.cookie = `${SITE_THEME_COOKIE}=${encodeURIComponent(slug)};path=/;max-age=${maxAge};SameSite=Lax${secure}`;
}

/**
 * Remember the visitor's chosen theme in the `site_theme` cookie and reload
 * the current page so the server renders the matching stylesheet, fonts and
 * first-paint background. Strips any dev `?theme=` query parameter so the
 * newly chosen cookie takes effect cleanly.
 */
export function selectSiteTheme(slug: string, currentSlug: string): boolean {
    if (
        typeof window === 'undefined' ||
        inFlight ||
        slug === '' ||
        slug === currentSlug
    ) {
        return false;
    }

    inFlight = true;
    writeThemeCookie(slug);

    const url = new URL(window.location.href);

    if (url.searchParams.has('theme')) {
        url.searchParams.delete('theme');
        window.location.replace(url.toString());
    } else {
        window.location.reload();
    }

    return true;
}

/**
 * Advance to the next registered theme in order (wrapping around), throttled
 * to at most once per THEME_CYCLE_COOLDOWN_MS even across fast reloads.
 */
export function cycleSiteTheme(
    themes: readonly SiteThemeOption[],
    currentSlug: string,
): boolean {
    if (typeof window === 'undefined' || inFlight || themes.length < 2) {
        return false;
    }

    const now = Date.now();
    const last = Math.max(lastCycleAt, readStoredCycleAt());

    if (now - last < THEME_CYCLE_COOLDOWN_MS) {
        return false;
    }

    const index = themes.findIndex((theme) => theme.slug === currentSlug);
    const next = themes[(index + 1) % themes.length];

    if (!next || next.slug === currentSlug) {
        return false;
    }

    lastCycleAt = now;
    writeStoredCycleAt(now);

    return selectSiteTheme(next.slug, currentSlug);
}
