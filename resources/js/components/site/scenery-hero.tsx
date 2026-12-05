import { usePage } from '@inertiajs/react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { Eyebrow } from '@/components/site/eyebrow';
import { SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { themeAsset } from '@/lib/theme';
import { cn } from '@/lib/utils';

type SceneryHeroProps = {
    /** The display headline. */
    title: ReactNode;
    /** Small capitals above the headline, e.g. the site's tagline. */
    eyebrow?: ReactNode;
    /** A line of body text under the headline. */
    subline?: ReactNode;
    /** The outlined call to action, e.g. "Enter the gallery". */
    action?: { label: string; href: string };
    /** Anything else to show under the headline. */
    children?: ReactNode;
    /** The headline element. 1 (default) on a page; lower inside one. */
    headingLevel?: 1 | 2 | 3;
    /**
     * The scenery is the page's largest image: by default it loads first
     * (fetchpriority="high"). Turn off when the hero is not at the top.
     */
    priority?: boolean;
    className?: string;
};

/**
 * Full-width scenery from the active theme (hero.svg) with the display
 * headline. The scenery is decoration: it has an empty alt and sits behind
 * the text, fading into the page at the bottom. The section's height does
 * not depend on the image, so nothing moves when it arrives.
 */
export function SceneryHero({
    title,
    eyebrow,
    subline,
    action,
    children,
    headingLevel = 1,
    priority = true,
    className,
}: SceneryHeroProps) {
    const { theme } = usePage().props;
    const titleId = useId();
    const Heading = `h${headingLevel}` as const;

    return (
        <section
            aria-labelledby={titleId}
            className={cn('relative isolate overflow-hidden', className)}
        >
            <img
                src={themeAsset(theme, 'hero.svg')}
                alt=""
                width={1440}
                height={940}
                decoding="async"
                loading={priority ? 'eager' : 'lazy'}
                fetchPriority={priority ? 'high' : 'auto'}
                className="absolute inset-0 -z-20 size-full object-cover object-bottom"
            />
            <div
                aria-hidden="true"
                className="pointer-events-none absolute inset-x-0 bottom-0 -z-10 h-56 bg-linear-to-b from-transparent to-background to-70%"
            />
            <div className="mx-auto flex min-h-[clamp(34rem,65.3vw,58.75rem)] max-w-6xl flex-col items-center gap-3.5 px-5 pt-32 pb-24 text-center sm:px-10 lg:pt-37.5">
                {eyebrow && (
                    <Eyebrow className="text-small tracking-eyebrow text-foreground">
                        {eyebrow}
                    </Eyebrow>
                )}
                <Heading
                    id={titleId}
                    className="text-display text-balance text-foreground"
                >
                    {title}
                </Heading>
                {subline && (
                    <p className="max-w-2xl text-body text-foreground">
                        {subline}
                    </p>
                )}
                {action && (
                    <Button
                        asChild
                        variant="outline"
                        className="mt-4 h-auto border-foreground bg-background/35 px-7.5 py-3.5 text-small tracking-eyebrow text-foreground uppercase shadow-none hover:bg-accent focus-visible:ring-ring motion-reduce:transition-none"
                    >
                        <SiteLink href={action.href}>{action.label}</SiteLink>
                    </Button>
                )}
                {children}
            </div>
        </section>
    );
}
