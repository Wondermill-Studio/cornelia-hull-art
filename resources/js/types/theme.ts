export type ThemeScheme = 'light' | 'dark';

/** The site theme shared with every page (HandleInertiaRequests). */
export type SiteTheme = {
    slug: string;
    name: string;
    scheme: ThemeScheme;
    /** Public URL of public/themes/{slug}, without a trailing slash. */
    assetBase: string;
};

/** Scenery files every theme provides in public/themes/{slug}/. */
export type ThemeAsset = 'hero.svg' | 'shore.svg' | 'cairn.svg';
