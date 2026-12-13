export type ThemeScheme = 'light' | 'dark';

/** The site theme shared with every page (HandleInertiaRequests). */
export type SiteTheme = {
    slug: string;
    name: string;
    scheme: ThemeScheme;
    /** Public URL of public/themes/{slug}, without a trailing slash. */
    assetBase: string;
};

/** One theme choice shown in the public footer theme picker. */
export type SiteThemeOption = {
    slug: string;
    name: string;
    scheme: ThemeScheme;
    /** Pigment dot colour defined in config/site.php. */
    swatch: string;
};

/** Scenery files every theme provides in public/themes/{slug}/. */
export type ThemeAsset = 'hero.webp' | 'shore.webp';
