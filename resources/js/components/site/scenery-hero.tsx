import { useId } from 'react';
import type { ReactNode } from 'react';
import { Eyebrow } from '@/components/site/eyebrow';
import { SceneryImage } from '@/components/site/scenery-image';
import { SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { PageMotion, PageScenery } from '@/motion';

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
    /** The headline element: h1 (default) on a page; lower inside one. */
    level?: 1 | 2 | 3;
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
    level = 1,
    priority = true,
    className,
}: SceneryHeroProps) {
    const titleId = useId();
    const Heading = `h${level}` as const;

    return (
        <section
            aria-labelledby={titleId}
            className={cn('relative isolate overflow-hidden', className)}
        >
            {/*
             * On a page with a transition the scenery and the words are
             * separate parts: the scenery stays while the words come and
             * go (docs/motion.md). Elsewhere both are plain blocks.
             */}
            <PageScenery className="pointer-events-none absolute inset-0 -z-10">
                <SceneryImage
                    file="hero.svg"
                    loading={priority ? 'eager' : 'lazy'}
                    fetchPriority={priority ? 'high' : 'auto'}
                    className="size-full object-cover object-top"
                />
                <div
                    aria-hidden="true"
                    className="absolute inset-x-0 bottom-0 h-56 bg-linear-to-b from-transparent to-background to-70%"
                />
            </PageScenery>
            {/*
             * The section keeps the scenery's own proportions (1440 × 940)
             * from 832px up to 1920px wide, so the sky stays behind the
             * text. Wider than that, the bottom (which fades out) is
             * cropped; narrower, the sides are.
             */}
            <PageMotion className="mx-auto flex min-h-[clamp(34rem,65.3vw,78.375rem)] max-w-7xl flex-col items-center gap-3.5 px-5 pt-32 pb-24 text-center text-shadow-scenery sm:px-10 lg:pt-37.5">
                {eyebrow && (
                    <Eyebrow className="text-small tracking-eyebrow text-foreground sm:text-[0.9375rem] sm:tracking-[0.26em]">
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
                        className="mt-4.5 h-auto border-foreground bg-background/35 px-7.5 py-3.5 text-small tracking-eyebrow text-foreground uppercase shadow-none hover:bg-accent focus-visible:ring-ring"
                    >
                        <SiteLink href={action.href}>{action.label}</SiteLink>
                    </Button>
                )}
                {children}
            </PageMotion>
        </section>
    );
}
