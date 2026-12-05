import { usePage } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { themeAsset } from '@/lib/theme';
import type { ThemeAsset } from '@/types';

/**
 * The canvas every theme draws its scenery on (docs/theming.md). The
 * components place and crop the files by these proportions.
 */
const canvas: Record<ThemeAsset, { width: number; height: number }> = {
    'hero.svg': { width: 1440, height: 940 },
    'shore.svg': { width: 1440, height: 300 },
    'cairn.svg': { width: 1440, height: 200 },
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
    const { theme } = usePage().props;

    return (
        <img
            src={themeAsset(theme, file)}
            alt=""
            {...canvas[file]}
            loading="lazy"
            decoding="async"
            {...props}
        />
    );
}
