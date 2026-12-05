import type { SiteTheme, ThemeAsset } from '@/types';

/** URL of one of the theme's scenery files in public/themes/{slug}/. */
export function themeAsset(theme: SiteTheme, file: ThemeAsset): string {
    return `${theme.assetBase}/${file}`;
}
