import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import type { ReactNode } from 'react';
import { ThemeScope } from '@/components/theme-scope';
import { ensureThemeLoaded, useActiveSiteTheme } from '@/lib/site-theme';

/**
 * Layout for the public site (pages in resources/js/pages/site/). Shows the
 * page in the active site theme. The server already puts the same
 * data-theme on <html>, so the first paint is themed; in-place theme switches
 * update both ThemeScope and <html> without reloading.
 */
export default function ThemedLayout({ children }: { children: ReactNode }) {
    const { theme } = usePage().props;
    const activeTheme = useActiveSiteTheme(theme);

    useEffect(() => {
        ensureThemeLoaded(activeTheme);
    }, [activeTheme]);

    return (
        <ThemeScope theme={activeTheme} className="min-h-svh">
            {children}
        </ThemeScope>
    );
}
