import type { ReactNode } from 'react';
import { SiteFooter } from '@/components/site/site-footer';
import { SiteHeader } from '@/components/site/site-header';
import { focusRing } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import type { SiteNavLink } from '@/types';

type SiteLayoutProps = {
    siteName: string;
    homeHref?: string;
    /** Main navigation, in the header and the mobile menu. */
    nav: SiteNavLink[];
    /** Footer links; the main navigation when left out. */
    footerLinks?: SiteNavLink[];
    /** Defaults to "© {siteName}". */
    copyright?: ReactNode;
    /** `overlay` when the page opens with a SceneryHero; otherwise `solid`. */
    header?: 'overlay' | 'solid';
    /**
     * `shoreline`: full panoramic shoreline (default for `overlay` pages).
     * `quiet`: lower-profile colophon shoreline (default for `solid` pages).
     */
    footerScenery?: 'shoreline' | 'quiet';
    /** A strip above the header, e.g. a notice that the shop is closed. */
    notice?: ReactNode;
    children: ReactNode;
};

/**
 * The shell of a public page: skip link, header, main and footer.
 *
 * It does not apply the theme. Pages in resources/js/pages/site/ already get
 * ThemedLayout (resources/js/app.tsx), which wraps them in ThemeScope; a
 * page renders SiteLayout inside that, with its content as children.
 */
export default function SiteLayout({
    siteName,
    homeHref,
    nav,
    footerLinks,
    copyright,
    header = 'overlay',
    footerScenery,
    notice,
    children,
}: SiteLayoutProps) {
    return (
        <div className="flex min-h-svh flex-col">
            <a
                href="#main"
                className={cn(
                    'sr-only z-50 bg-background px-4 py-3 font-semibold text-foreground focus:not-sr-only focus:fixed focus:top-3 focus:left-3',
                    focusRing,
                )}
            >
                Skip to content
            </a>
            {notice}
            <div className="relative flex flex-1 flex-col">
                <SiteHeader
                    siteName={siteName}
                    homeHref={homeHref}
                    links={nav}
                    variant={header}
                />
                <main id="main" tabIndex={-1} className="flex-1 outline-none">
                    {children}
                </main>
            </div>
            <SiteFooter
                siteName={siteName}
                links={footerLinks ?? nav}
                copyright={copyright}
                scenery={
                    footerScenery ??
                    (header === 'solid' ? 'quiet' : 'shoreline')
                }
            />
        </div>
    );
}
