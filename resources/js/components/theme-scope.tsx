import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';
import type { SiteTheme } from '@/types';

type ThemeScopeProps = ComponentProps<'div'> & {
    theme: Pick<SiteTheme, 'slug' | 'scheme'>;
};

/**
 * Applies a site theme to everything inside it: the theme's CSS variables
 * (resources/css/themes/{slug}.css) and, through data-scheme, Tailwind's
 * dark: variant. The theme's stylesheet must be loaded on the page; the
 * `themed` route middleware does that for public pages.
 */
export function ThemeScope({ theme, className, ...props }: ThemeScopeProps) {
    return (
        <div
            data-theme={theme.slug}
            data-scheme={theme.scheme}
            className={cn('bg-background font-body text-foreground', className)}
            {...props}
        />
    );
}
