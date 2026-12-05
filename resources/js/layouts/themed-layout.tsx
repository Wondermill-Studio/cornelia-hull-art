import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { ThemeScope } from '@/components/theme-scope';

/**
 * Layout for the public site (pages in resources/js/pages/site/). Shows the
 * page in the active site theme. The server already puts the same
 * data-theme on <html>, so the first paint is themed.
 */
export default function ThemedLayout({ children }: { children: ReactNode }) {
    const { theme } = usePage().props;

    return (
        <ThemeScope theme={theme} className="min-h-svh">
            {children}
        </ThemeScope>
    );
}
