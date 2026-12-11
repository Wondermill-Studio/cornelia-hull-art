import { useSyncExternalStore } from 'react';
import { flushSync } from 'react-dom';
import { reportProblem } from '@/lib/visit-problems';
import type { SiteTheme, SiteThemeOption, ThemeScheme } from '@/types';

/** Cookie name matching App\Support\Themes::COOKIE (unencrypted, same-site). */
export const SITE_THEME_COOKIE = 'site_theme';

/** Brief pause after a theme change before the home logo accepts another cycle. */
export const THEME_CYCLE_COOLDOWN_MS = 1000;

type ThemeFontManifest = {
    alias: string;
    family: string;
    css: string;
};

type ThemeManifest = {
    slug: string;
    name: string;
    scheme: ThemeScheme;
    background: string;
    assetBase: string;
    headline: string;
    stylesheetUrl: string;
    fonts: ThemeFontManifest[];
};

type ActiveThemeOverride = SiteTheme & {
    headline: string;
};

let initialDocumentTheme: string | null | undefined;
let activeOverride: ActiveThemeOverride | null = null;
let inFlight = false;
let cooldownActive = false;
let cooldownTimer: number | null = null;

const themeListeners = new Set<() => void>();
const cooldownListeners = new Set<() => void>();
const manifestCache = new Map<string, Promise<ThemeManifest>>();
const loadedStylesheets = new Set<string>();
const loadedFontAliases = new Set<string>();

function notifyTheme(): void {
    for (const listener of themeListeners) {
        listener();
    }
}

function notifyCooldown(): void {
    for (const listener of cooldownListeners) {
        listener();
    }
}

function getInitialDocumentTheme(): string | null {
    if (typeof document === 'undefined') {
        return null;
    }

    if (initialDocumentTheme === undefined) {
        initialDocumentTheme = document.documentElement.dataset.theme ?? null;
    }

    return initialDocumentTheme;
}

function delay(ms: number): Promise<void> {
    return new Promise((resolve) => {
        window.setTimeout(resolve, ms);
    });
}

function writeThemeCookie(slug: string): void {
    const maxAge = 365 * 24 * 60 * 60;
    const secure = window.location.protocol === 'https:' ? ';Secure' : '';
    document.cookie = `${SITE_THEME_COOKIE}=${encodeURIComponent(slug)};path=/;max-age=${maxAge};SameSite=Lax${secure}`;
}

function stripPreviewQueryParam(): void {
    const url = new URL(window.location.href);

    if (!url.searchParams.has('theme')) {
        return;
    }

    url.searchParams.delete('theme');
    window.history.replaceState(window.history.state, '', url.toString());
}

function fetchThemeManifest(slug: string): Promise<ThemeManifest> {
    const cached = manifestCache.get(slug);

    if (cached) {
        return cached;
    }

    const request = fetch(`/themes/${encodeURIComponent(slug)}/manifest`, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    })
        .then(async (response) => {
            if (!response.ok) {
                throw new Error(`Theme manifest failed (${response.status})`);
            }

            return (await response.json()) as ThemeManifest;
        })
        .catch((error: unknown) => {
            manifestCache.delete(slug);
            throw error;
        });

    manifestCache.set(slug, request);

    return request;
}

function loadThemeStylesheet(slug: string, url: string): Promise<void> {
    if (
        typeof document === 'undefined' ||
        url === '' ||
        slug === getInitialDocumentTheme() ||
        loadedStylesheets.has(slug)
    ) {
        loadedStylesheets.add(slug);

        return Promise.resolve();
    }

    const existing = Array.from(
        document.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]'),
    ).some(
        (link) =>
            link.dataset.siteThemeCss === slug ||
            link.href === url ||
            link.getAttribute('href') === url,
    );

    if (existing) {
        loadedStylesheets.add(slug);

        return Promise.resolve();
    }

    return new Promise((resolve) => {
        const link = document.createElement('link');
        let settled = false;

        const finish = () => {
            if (settled) {
                return;
            }

            settled = true;
            loadedStylesheets.add(slug);
            resolve();
        };

        link.rel = 'stylesheet';
        link.href = url;
        link.dataset.siteThemeCss = slug;
        link.addEventListener('load', finish, { once: true });
        link.addEventListener('error', finish, { once: true });
        document.head.append(link);
        window.setTimeout(finish, 4000);
    });
}

async function loadThemeFonts(fonts: ThemeFontManifest[]): Promise<void> {
    if (typeof document === 'undefined' || fonts.length === 0) {
        return;
    }

    const existingStyleText = Array.from(
        document.head.querySelectorAll('style'),
    )
        .map((style) => style.textContent ?? '')
        .join('\n');

    const families = new Set<string>();

    for (const font of fonts) {
        if (font.family) {
            families.add(font.family);
        }

        if (
            font.css === '' ||
            loadedFontAliases.has(font.alias) ||
            existingStyleText.includes(`.font-${font.alias}`)
        ) {
            loadedFontAliases.add(font.alias);

            continue;
        }

        const style = document.createElement('style');
        style.dataset.siteFontAlias = font.alias;
        style.textContent = font.css;
        document.head.append(style);
        loadedFontAliases.add(font.alias);
    }

    if (families.size === 0 || !('fonts' in document)) {
        return;
    }

    await Promise.race([
        Promise.allSettled(
            Array.from(families, (family) =>
                document.fonts.load(`400 1rem "${family}"`),
            ),
        ),
        delay(350),
    ]);
}

async function preloadThemeScenery(assetBase: string): Promise<void> {
    if (typeof document === 'undefined') {
        return;
    }

    const files = ['shore.webp'];

    if (
        document.querySelector('.scenery-stage--hero, .scenery-stage--gallery')
    ) {
        files.unshift('hero.webp');
    }

    await Promise.race([
        Promise.allSettled(
            files.map((file) => {
                const image = new Image();
                image.decoding = 'async';
                image.src = `${assetBase}/${file}`;

                return typeof image.decode === 'function'
                    ? image.decode()
                    : new Promise<void>((resolve) => {
                          image.addEventListener('load', () => resolve(), {
                              once: true,
                          });
                          image.addEventListener('error', () => resolve(), {
                              once: true,
                          });
                      });
            }),
        ),
        delay(1500),
    ]);
}

function applyDocumentTheme(
    slug: string,
    scheme: ThemeScheme,
    background?: string,
): void {
    if (typeof document === 'undefined') {
        return;
    }

    document.documentElement.dataset.theme = slug;
    document.documentElement.dataset.scheme = scheme;

    if (background) {
        document.documentElement.style.backgroundColor = background;
    }

    const colorSchemeMeta = document.querySelector<HTMLMetaElement>(
        'meta[name="color-scheme"]',
    );

    if (colorSchemeMeta) {
        colorSchemeMeta.content = scheme;
    }
}

/**
 * Whether the page holds something a visitor wrote: a field of the page
 * (not of the header or footer) with words in it. A page load would throw
 * it away. A field the page filled in itself counts too: it cannot be told
 * from her own typing, and holding back a reload costs nothing.
 */
function pageHoldsTyping(): boolean {
    const fields = document.querySelectorAll<
        HTMLInputElement | HTMLTextAreaElement
    >('main textarea, main input');
    const typed = new Set([
        'text',
        'email',
        'tel',
        'url',
        'search',
        'number',
        'password',
    ]);

    for (const field of fields) {
        if (
            (field instanceof HTMLTextAreaElement || typed.has(field.type)) &&
            !field.disabled &&
            !field.readOnly &&
            field.value.trim() !== ''
        ) {
            return true;
        }
    }

    return (
        document.querySelector(
            'main [contenteditable]:not([contenteditable="false"]):not(:empty)',
        ) !== null
    );
}

function startHomeLogoCooldown(durationMs: number): void {
    if (typeof window === 'undefined') {
        return;
    }

    if (cooldownTimer !== null) {
        window.clearTimeout(cooldownTimer);
    }

    cooldownActive = true;
    notifyCooldown();
    cooldownTimer = window.setTimeout(() => {
        cooldownTimer = null;
        cooldownActive = false;
        notifyCooldown();
    }, durationMs);
}

function subscribeTheme(listener: () => void): () => void {
    themeListeners.add(listener);

    return () => {
        themeListeners.delete(listener);
    };
}

function getThemeOverrideSnapshot(): ActiveThemeOverride | null {
    return activeOverride;
}

function getServerThemeOverrideSnapshot(): ActiveThemeOverride | null {
    return null;
}

/**
 * The active public site theme, reflecting any in-place visitor theme switch
 * immediately without waiting for a full page reload.
 */
export function useActiveSiteTheme(serverTheme: SiteTheme): SiteTheme {
    const override = useSyncExternalStore(
        subscribeTheme,
        getThemeOverrideSnapshot,
        getServerThemeOverrideSnapshot,
    );

    return override ?? serverTheme;
}

/**
 * The Home hero headline for the active theme (honouring any custom headline
 * set in Studio -> Site settings, returned by the theme manifest endpoint).
 */
export function useActiveSiteHeadline(serverHeadline: string): string {
    const override = useSyncExternalStore(
        subscribeTheme,
        getThemeOverrideSnapshot,
        getServerThemeOverrideSnapshot,
    );

    return override?.headline ?? serverHeadline;
}

function subscribeHomeLogoCooldown(listener: () => void): () => void {
    cooldownListeners.add(listener);

    return () => {
        cooldownListeners.delete(listener);
    };
}

function getHomeLogoCooldownSnapshot(): boolean {
    return inFlight || cooldownActive;
}

function getServerHomeLogoCooldownSnapshot(): boolean {
    return false;
}

/**
 * Whether the home-page logo theme switcher is currently paused after a theme
 * change (stays steady in memory with zero reload flicker).
 */
export function useHomeLogoCooldown(): boolean {
    return useSyncExternalStore(
        subscribeHomeLogoCooldown,
        getHomeLogoCooldownSnapshot,
        getServerHomeLogoCooldownSnapshot,
    );
}

/**
 * Ensure the stylesheet and fonts for a server-rendered theme slug are present
 * on the document (e.g. if a server-side default theme changed mid-session).
 */
export function ensureThemeLoaded(theme: SiteTheme): void {
    if (
        typeof window === 'undefined' ||
        theme.slug === getInitialDocumentTheme() ||
        loadedStylesheets.has(theme.slug)
    ) {
        return;
    }

    void fetchThemeManifest(theme.slug)
        .then(async (manifest) => {
            await Promise.all([
                loadThemeStylesheet(manifest.slug, manifest.stylesheetUrl),
                loadThemeFonts(manifest.fonts),
            ]);
            applyDocumentTheme(
                manifest.slug,
                manifest.scheme,
                manifest.background,
            );
        })
        .catch(() => {
            // Leave existing styles untouched if offline.
        });
}

type SelectThemeOptions = {
    /** Pause the home-page logo theme switcher briefly after this change. */
    pauseLogo?: boolean;
};

/**
 * Remember the visitor's chosen theme in the `site_theme` cookie and switch
 * smoothly in place (preloading CSS, fonts and scenery, then cross-fading via
 * the View Transition API when available) without reloading or losing scroll.
 * Falls back to a clean reload if the manifest cannot be fetched, unless the
 * page holds something typed: then nothing changes and a notice says so.
 */
export function selectSiteTheme(
    slug: string,
    currentSlug: string,
    options: SelectThemeOptions = {},
): boolean {
    if (
        typeof window === 'undefined' ||
        inFlight ||
        slug === '' ||
        slug === currentSlug
    ) {
        return false;
    }

    inFlight = true;

    if (options.pauseLogo) {
        startHomeLogoCooldown(THEME_CYCLE_COOLDOWN_MS);
    } else {
        notifyCooldown();
    }

    void (async () => {
        try {
            const manifest = await fetchThemeManifest(slug);

            await Promise.all([
                loadThemeStylesheet(manifest.slug, manifest.stylesheetUrl),
                loadThemeFonts(manifest.fonts),
                preloadThemeScenery(manifest.assetBase),
            ]);

            writeThemeCookie(manifest.slug);
            stripPreviewQueryParam();

            const commit = () => {
                applyDocumentTheme(
                    manifest.slug,
                    manifest.scheme,
                    manifest.background,
                );
                flushSync(() => {
                    activeOverride = {
                        slug: manifest.slug,
                        name: manifest.name,
                        scheme: manifest.scheme,
                        assetBase: manifest.assetBase,
                        headline: manifest.headline,
                    };
                    notifyTheme();
                });
            };

            const reduced = window.matchMedia(
                '(prefers-reduced-motion: reduce)',
            ).matches;
            const doc = document as Document & {
                startViewTransition?: (update: () => void) => {
                    finished: Promise<void>;
                };
            };

            if (!reduced && typeof doc.startViewTransition === 'function') {
                document.documentElement.dataset.themeTransition = '';

                try {
                    const transition = doc.startViewTransition(commit);
                    await transition.finished.catch(() => undefined);
                } finally {
                    delete document.documentElement.dataset.themeTransition;
                }
            } else {
                commit();
            }
        } catch {
            // Network or manifest failure. A page with something typed
            // into it is left exactly as it is, in the look it has, and
            // says so: loading the page afresh would throw her words away
            // (the design audit's AU-64). She can choose the look again.
            if (pageHoldsTyping()) {
                reportProblem('look');

                return;
            }

            // Otherwise fall back to a server reload.
            writeThemeCookie(slug);

            const url = new URL(window.location.href);

            if (url.searchParams.has('theme')) {
                url.searchParams.delete('theme');
                window.location.replace(url.toString());
            } else {
                window.location.reload();
            }
        } finally {
            inFlight = false;
            notifyCooldown();
        }
    })();

    return true;
}

/**
 * Advance to the next registered theme in order (wrapping around), blocked
 * while a theme change or post-change logo cooldown is active.
 */
export function cycleSiteTheme(
    themes: readonly SiteThemeOption[],
    currentSlug: string,
): boolean {
    if (
        typeof window === 'undefined' ||
        themes.length < 2 ||
        getHomeLogoCooldownSnapshot()
    ) {
        return false;
    }

    const index = themes.findIndex((theme) => theme.slug === currentSlug);
    const next = themes[(index + 1) % themes.length];

    if (!next || next.slug === currentSlug) {
        return false;
    }

    return selectSiteTheme(next.slug, currentSlug, { pauseLogo: true });
}
