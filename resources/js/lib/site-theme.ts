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
    /** The theme's tokens, as text (App\Support\ThemeStyles). */
    css: string;
    fonts: ThemeFontManifest[];
};

type ActiveThemeOverride = SiteTheme & {
    headline: string;
};

/** How long a look may take to arrive before the change is given up. */
const MANIFEST_TIMEOUT_MS = 10_000;

/**
 * The look on the page when it is not the one the server named: chosen by
 * the visitor, or put there for a browser that asks for dark pages.
 */
let activeOverride: ActiveThemeOverride | null = themeForDevice();
/**
 * The look the server named for this document. It stays the one shown until
 * another has arrived whole, even if a later answer names another.
 */
let documentTheme: SiteTheme | null = null;
let inFlight = false;
/** How many times the visitor has chosen a look on this page. */
let choices = 0;
let cooldownActive = false;
let cooldownTimer: number | null = null;

const themeListeners = new Set<() => void>();
const cooldownListeners = new Set<() => void>();
const manifestCache = new Map<string, Promise<ThemeManifest>>();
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

/**
 * The look a script in the document's head put in place because the browser
 * asks for dark pages and the visitor has chosen none
 * (resources/views/app.blade.php). It chose before anything was drawn; this
 * only takes note, so that the first drawing agrees with it.
 */
function themeForDevice(): ActiveThemeOverride | null {
    if (typeof window === 'undefined') {
        return null;
    }

    const dark = window.siteThemeForDevice?.dark;

    return dark && document.documentElement.dataset.theme === dark.slug
        ? dark
        : null;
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

/** Whether a choice of hers is remembered, made here or in another tab. */
function hasChosenTheme(): boolean {
    return document.cookie
        .split('; ')
        .some((entry) => entry.startsWith(`${SITE_THEME_COOKIE}=`));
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
        signal: AbortSignal.timeout(MANIFEST_TIMEOUT_MS),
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

/**
 * Put a theme's tokens in the document. They came with the manifest, so
 * there is no second file to be slow or fail; without them the look is
 * refused, because its painting behind another palette's words cannot be
 * read.
 */
function addThemeTokens(slug: string, css: string): void {
    if (css === '') {
        throw new Error(`The look ${slug} came without its colours`);
    }

    const there = Array.from(
        document.querySelectorAll<HTMLElement>('style[data-site-theme-css]'),
    ).some((style) => style.dataset.siteThemeCss === slug);

    if (there) {
        return;
    }

    const style = document.createElement('style');
    style.dataset.siteThemeCss = slug;
    style.textContent = css;
    document.head.append(style);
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

    if (document.querySelector('.scenery-stage--hero')) {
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
        // "only", as the server writes it (App\Support\Theme::colorScheme()).
        colorSchemeMeta.content = `only ${scheme}`;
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

    return override ?? themeOfDocument(serverTheme);
}

/**
 * The look the server named when this document was loaded. A later answer
 * may name another (the default was changed in the studio meanwhile): that
 * one is shown once it is here (followServerTheme), not before.
 */
function themeOfDocument(serverTheme: SiteTheme): SiteTheme {
    if (typeof window === 'undefined') {
        return serverTheme;
    }

    documentTheme ??= serverTheme;

    return documentTheme;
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

/** Everything a look needs, fetched; nothing on the page changes yet. */
async function fetchLook(slug: string): Promise<ThemeManifest> {
    const manifest = await fetchThemeManifest(slug);

    addThemeTokens(manifest.slug, manifest.css);
    await Promise.all([
        loadThemeFonts(manifest.fonts),
        preloadThemeScenery(manifest.assetBase),
    ]);

    return manifest;
}

/**
 * Put a look that has arrived on the page: the document, the scenery and the
 * headline in one step, cross-fading where the browser can.
 */
async function showLook(manifest: ThemeManifest): Promise<void> {
    const commit = () => {
        applyDocumentTheme(manifest.slug, manifest.scheme, manifest.background);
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

    if (reduced || typeof doc.startViewTransition !== 'function') {
        commit();

        return;
    }

    document.documentElement.dataset.themeTransition = '';

    try {
        const transition = doc.startViewTransition(commit);
        await transition.finished.catch(() => undefined);
    } finally {
        delete document.documentElement.dataset.themeTransition;
    }
}

/**
 * Change the look without the visitor having asked: nothing is remembered,
 * and one that cannot be had leaves the page as it is. It stands in
 * nobody's way: a look chosen while this one is being fetched is the one
 * shown.
 */
async function showUnasked(slug: string): Promise<void> {
    if (inFlight || document.documentElement.dataset.theme === slug) {
        return;
    }

    const before = choices;

    try {
        const manifest = await fetchLook(slug);

        if (choices === before) {
            await showLook(manifest);
        }
    } catch {
        // The look on the page stays, whole.
    }
}

/**
 * The server has named another look than this document was loaded with: the
 * default was changed in the studio meanwhile. Shown once it has arrived,
 * unless the page already has a look of its own.
 */
export function followServerTheme(theme: SiteTheme): void {
    if (
        typeof window !== 'undefined' &&
        activeOverride === null &&
        theme.slug !== themeOfDocument(theme).slug
    ) {
        void showUnasked(theme.slug);
    }
}

/**
 * While the visitor has chosen no look, the page goes on following the
 * device: dark at dusk if that is what it is set to, and light again.
 */
export function followDevice(): (() => void) | undefined {
    const looks = window.siteThemeForDevice;

    if (!looks) {
        return undefined;
    }

    const query = window.matchMedia('(prefers-color-scheme: dark)');
    let following = false;
    const onChange = async () => {
        if (following) {
            return;
        }

        following = true;

        // Once more after each change, for a device that changed again (or
        // back) while the look was on its way.
        for (let asked: boolean | null = null; asked !== query.matches;) {
            asked = query.matches;

            if (hasChosenTheme()) {
                break;
            }

            await showUnasked(asked ? looks.dark.slug : looks.light);
        }

        following = false;
    };

    query.addEventListener('change', onChange);

    return () => query.removeEventListener('change', onChange);
}

type SelectThemeOptions = {
    /** Pause the home-page logo theme switcher briefly after this change. */
    pauseLogo?: boolean;
};

/**
 * Remember the visitor's chosen theme in the `site_theme` cookie and switch
 * smoothly in place (fetching colours, fonts and scenery, then cross-fading via
 * the View Transition API when available) without reloading or losing scroll.
 * Falls back to a clean reload if the manifest cannot be fetched, unless the
 * page holds something typed: then nothing changes and a notice says so.
 */
export function selectSiteTheme(
    slug: string,
    currentSlug: string,
    options: SelectThemeOptions = {},
): boolean {
    if (typeof window === 'undefined' || inFlight || slug === '') {
        return false;
    }

    choices += 1;

    if (slug === currentSlug) {
        // The look she already has, pressed: now it is her choice, and the
        // device no longer decides.
        writeThemeCookie(slug);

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
            const manifest = await fetchLook(slug);

            writeThemeCookie(manifest.slug);
            stripPreviewQueryParam();
            await showLook(manifest);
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
