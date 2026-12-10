import type { ComponentProps } from 'react';
import { useActiveSiteTheme } from '@/lib/site-theme';
import { themeAsset } from '@/lib/theme';
import { useOwnPage } from '@/motion';
import type { ThemeAsset } from '@/types';

/**
 * The panoramic canvas every theme paints its scenery on (docs/theming.md).
 * The components frame and mask the files by these proportions (3.21:1).
 */
const canvas: Record<ThemeAsset, { width: number; height: number }> = {
    'hero.webp': { width: 2424, height: 756 },
    'shore.webp': { width: 2424, height: 756 },
};

type SceneryImageProps = Omit<
    ComponentProps<'img'>,
    'src' | 'alt' | 'width' | 'height'
> & {
    file: ThemeAsset;
};

/**
 * One of the active theme's scenery files. Scenery is decoration: it has an
 * empty alt, loads lazily unless told otherwise, and may be cropped (with
 * object-cover in className); artwork never is.
 */
export function SceneryImage({ file, ...props }: SceneryImageProps) {
    const { theme } = useOwnPage().props;
    const activeTheme = useActiveSiteTheme(theme);

    return (
        <img
            src={themeAsset(activeTheme, file)}
            alt=""
            {...canvas[file]}
            loading="lazy"
            decoding="async"
            {...props}
        />
    );
}
