import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { themeAsset } from '@/lib/theme';
import { cn } from '@/lib/utils';
import type { SiteNavLink } from '@/types';

/** Glints on the water: x, y and width on a 1440 × 340 board, opacity. */
const ripples: [number, number, number, number][] = [
    [251, 69, 108, 0.44],
    [506, 109, 168, 0.31],
    [829, 59, 132, 0.38],
    [1072, 129, 96, 0.38],
    [368, 189, 144, 0.25],
    [945, 209, 180, 0.25],
    [153, 249, 84, 0.22],
    [1210, 89, 120, 0.31],
];

function Ripples() {
    return (
        <div
            aria-hidden="true"
            className="pointer-events-none absolute inset-x-0 top-0 -z-10 aspect-[1440/340]"
        >
            {ripples.map(([x, y, width, opacity]) => (
                <span
                    key={`${x}-${y}`}
                    className="absolute h-px rounded-full bg-linear-to-r from-transparent via-ripple to-transparent"
                    style={{
                        left: `${(x / 1440) * 100}%`,
                        top: `${(y / 340) * 100}%`,
                        width: `${(width / 1440) * 100}%`,
                        opacity,
                    }}
                />
            ))}
        </div>
    );
}

/** Shore and its reflection share their size, so they line up. */
const shoreSize = 'block h-auto min-h-24 w-full object-cover';

type SiteFooterProps = {
    siteName: string;
    links: SiteNavLink[];
    /** Defaults to "© {siteName}". */
    copyright?: ReactNode;
    /**
     * `shoreline` (default): the theme's shore, its reflection in tinted
     * water, and the cairn. `cairn`: only the cairn, on the page background.
     */
    scenery?: 'shoreline' | 'cairn';
    className?: string;
};

/**
 * The foot of every public page: theme scenery, footer links and the
 * copyright line. The scenery images are decoration (empty alt).
 */
export function SiteFooter({
    siteName,
    links,
    copyright,
    scenery = 'shoreline',
    className,
}: SiteFooterProps) {
    const { theme } = usePage().props;
    const shoreline = scenery === 'shoreline';

    return (
        <footer className={className}>
            {shoreline && (
                <img
                    src={themeAsset(theme, 'shore.svg')}
                    alt=""
                    width={1440}
                    height={300}
                    loading="lazy"
                    decoding="async"
                    className={shoreSize}
                />
            )}
            <div
                className={cn(
                    'relative isolate flex flex-col items-center gap-3 overflow-hidden pt-2.5 pb-10 text-center',
                    shoreline &&
                        'bg-linear-to-b from-scenery via-scenery-deep via-40% to-background',
                )}
            >
                {shoreline && (
                    <>
                        <img
                            src={themeAsset(theme, 'shore.svg')}
                            alt=""
                            width={1440}
                            height={300}
                            loading="lazy"
                            decoding="async"
                            className={cn(
                                shoreSize,
                                'pointer-events-none absolute inset-x-0 top-0 -z-10 -translate-y-[12.5%] -scale-y-100 opacity-30 blur-[1.5px]',
                            )}
                        />
                        <Ripples />
                    </>
                )}
                <img
                    src={themeAsset(theme, 'cairn.svg')}
                    alt=""
                    width={1440}
                    height={200}
                    loading="lazy"
                    decoding="async"
                    className="block h-auto min-h-28 w-full object-cover"
                />
                <nav aria-label="Footer" className="px-5">
                    <ul className="flex flex-wrap justify-center gap-x-7.5 gap-y-2 font-semibold">
                        {links.map((link) => (
                            <li key={link.href + link.label}>
                                <SiteLink
                                    href={link.href}
                                    className={cn(
                                        'text-foreground underline-offset-4 hover:underline',
                                        focusRing,
                                    )}
                                >
                                    {link.label}
                                </SiteLink>
                            </li>
                        ))}
                    </ul>
                </nav>
                <p className="px-5 text-caption text-muted-foreground">
                    {copyright ?? `© ${siteName}`}
                </p>
            </div>
        </footer>
    );
}
