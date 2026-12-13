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
    /** Called when a visitor picks another theme from the footer picker. */
    onSelectTheme?: (slug: string) => void;
    className?: string;
};

/**
 * Under a sparse exhibition (ExhibitionPage): the painting is put away and
 * the footer is as tall as its links, the theme dot and the copyright
 * line need. The footer and everything in it stay in the page, so
 * nothing loses the keyboard's focus. When the exhibition itself changed
 * (a filter), the height and the painting ease from one state to the
 * other; a page that arrives finds the footer already as it should be.
 * The variants are in app.css.
 */
const sparse = {
    footer: cn(
        // Room over the links where they fill the footer (a phone).
        'sparse-exhibition:min-h-36 sparse-exhibition:pt-4',
        'changed-exhibition:transition-[min-height] changed-exhibition:duration-slow changed-exhibition:ease-standard',
    ),
    scenery: cn(
        'sparse-exhibition:opacity-0',
        'changed-exhibition:transition-opacity changed-exhibition:duration-slow changed-exhibition:ease-standard',
    ),
    // No painting behind the words: no shadow to lift them off it.
    words: 'sparse-exhibition:text-shadow-none',
};

/**
 * The foot of every public page: the theme's painted 3.21:1 shoreline
 * panorama (dissolving softly into mist on ultrawides), footer links, the
 * theme dot and the copyright line. The scenery images are decoration
 * (empty alt). Under a sparse exhibition it is the links, the dot and the
 * line alone (`sparse`, above).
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
                sparse.footer,
                className,
            )}
        >
            <SceneryStage variant={scenery} className={sparse.scenery} />
            <div
                className={cn(
                    'relative z-10 flex flex-col items-center gap-3 text-shadow-scenery',
                    sparse.words,
                )}
            >
                {/*
                  From `sm` up the links and the theme dot share one row
                  that does not wrap: when the links run to several lines
                  the dot stays to their right, level with the last line,
                  and is not left on a line of its own. The margin under
                  the links centres one line of them on the dot. On a
                  phone the dot goes beneath the links, centred.
                */}
                <div className="flex flex-wrap items-center justify-center gap-x-7.5 gap-y-2.5 sm:flex-nowrap sm:items-end">
                    <nav aria-label="Footer" className="min-w-0 sm:mb-1.25">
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
                            className="shrink-0"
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
