import type { ReactNode } from 'react';
import { SceneryStage } from '@/components/site/scenery-stage';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { SiteThemePicker } from '@/components/site/site-theme-picker';
import { cn } from '@/lib/utils';
import type { SiteNavLink, SiteThemeOption } from '@/types';

type SiteFooterProps = {
    siteName: string;
    links: SiteNavLink[];
    /** Defaults to "© {siteName}". */
    copyright?: ReactNode;
    /**
     * `shoreline` (default): full panoramic shoreline for Home and Gallery.
     * `quiet`: quieter, lower-profile colophon shoreline for content pages.
     */
    scenery?: 'shoreline' | 'quiet';
    /** Available themes for the public footer theme picker. */
    themes?: readonly SiteThemeOption[];
    /** Active theme slug for the footer theme picker. */
    activeTheme?: string;
    /** Called when a visitor picks another theme from the footer dots. */
    onSelectTheme?: (slug: string) => void;
    className?: string;
};

/**
 * The foot of every public page: the theme's painted 3.21:1 shoreline
 * panorama (dissolving softly into mist on ultrawides), footer links and the
 * copyright line. The scenery images are decoration (empty alt).
 */
export function SiteFooter({
    siteName,
    links,
    copyright,
    scenery = 'shoreline',
    themes,
    activeTheme,
    onSelectTheme,
    className,
}: SiteFooterProps) {
    const quiet = scenery === 'quiet';
    const showPicker =
        themes !== undefined &&
        themes.length > 1 &&
        activeTheme !== undefined &&
        onSelectTheme !== undefined;

    return (
        <footer
            data-scenery={scenery}
            className={cn(
                'relative isolate flex flex-col items-center justify-end gap-3 overflow-hidden px-5 text-center',
                quiet
                    ? 'mt-10 min-h-[clamp(13.5rem,16vw,17.5rem)] pb-8'
                    : 'mt-6 min-h-[clamp(19rem,26vw,27rem)] pb-10',
                className,
            )}
        >
            <SceneryStage variant={scenery} />
            <div className="relative z-10 flex flex-col items-center gap-3 text-shadow-scenery">
                <div className="flex flex-wrap items-center justify-center gap-x-7.5 gap-y-2.5">
                    <nav aria-label="Footer">
                        {/* Links get a 40px tall target; the negative margin keeps tight spacing. */}
                        <ul className="-my-2.5 flex flex-wrap justify-center gap-x-7.5 font-semibold">
                            {links.map((link) => (
                                <li key={link.href + link.label}>
                                    <SiteLink
                                        href={link.href}
                                        className={cn(
                                            'inline-block py-2.5 text-foreground underline-offset-4 hover:underline',
                                            focusRing,
                                        )}
                                    >
                                        {link.label}
                                    </SiteLink>
                                </li>
                            ))}
                        </ul>
                    </nav>
                    {showPicker && (
                        <SiteThemePicker
                            themes={themes}
                            active={activeTheme}
                            onSelect={onSelectTheme}
                        />
                    )}
                </div>
                <p className="text-caption text-foreground/85">
                    {copyright ?? `© ${siteName}`}
                </p>
            </div>
        </footer>
    );
}
