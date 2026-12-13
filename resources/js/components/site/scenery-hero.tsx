import { useId } from 'react';
import type { ReactNode } from 'react';
import { Eyebrow } from '@/components/site/eyebrow';
import { PhraseLine } from '@/components/site/phrase-line';
import { SceneryStage } from '@/components/site/scenery-stage';
import { SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { useActiveSiteTheme } from '@/lib/site-theme';
import { cn } from '@/lib/utils';
import { PageMotion, PageScenery, useOwnPage } from '@/motion';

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
    /**
     * Allow the hero's bottom fade to bleed 10rem below the section (e.g.
     * softly behind the Featured panel on the home page).
     */
    bleedBottom?: boolean;
    className?: string;
};

/**
 * Full-width scenery from the active theme (hero.webp) with the display
 * headline. The scenery is decoration: it has an empty alt and sits behind
 * the text, fading into the page at the bottom and dissolving softly into
 * horizon mist on ultrawide monitors. The section's height does not depend
 * on the image, so nothing moves when it arrives.
 */
export function SceneryHero({
    title,
    eyebrow,
    subline,
    action,
    children,
    level = 1,
    priority = true,
    bleedBottom = false,
    className,
}: SceneryHeroProps) {
    const titleId = useId();
    const Heading = `h${level}` as const;
    const activeTheme = useActiveSiteTheme(useOwnPage().props.theme);

    return (
        <section
            aria-labelledby={titleId}
            className={cn(
                'relative isolate',
                bleedBottom ? 'overflow-x-clip' : 'overflow-hidden',
                className,
            )}
        >
            {/*
             * On a page with a transition the scenery and the words are
             * separate parts: the scenery stays while the words come and
             * go (docs/motion.md). Elsewhere both are plain blocks.
             */}
            <PageScenery className="pointer-events-none absolute inset-0 -z-10">
                <SceneryStage
                    variant="hero"
                    extendedFade={bleedBottom}
                    priority={priority}
                />
            </PageScenery>
            {/*
             * The 3.21:1 panoramic painting fills edge-to-edge up to QHD wide
             * displays with balanced vertical framing, and dissolves smoothly
             * into atmospheric mist past its natural extended width.
             */}
            <PageMotion className="mx-auto flex min-h-[clamp(34rem,54vw,56rem)] max-w-7xl flex-col items-center gap-3.5 px-5 pt-32 pb-28 text-center text-shadow-scenery sm:px-10 lg:pt-33 lg:pb-40">
                {/*
                 * The headline and the line above it are a title over a
                 * picture, pressed and dragged over by accident: they are
                 * not selectable (`select-none`). Ordinary text is.
                 */}
                {/*
                 * A tagline of several phrases keeps each phrase whole:
                 * one line where it fits, one phrase to a line where it
                 * does not (PhraseLine, which needs the container).
                 */}
                {eyebrow && (
                    <Eyebrow className="@container w-full text-small tracking-eyebrow text-foreground select-none sm:text-[0.9375rem] sm:tracking-[0.26em]">
                        {typeof eyebrow === 'string' ? (
                            <PhraseLine text={eyebrow} />
                        ) : (
                            eyebrow
                        )}
                    </Eyebrow>
                )}
                <Heading
                    id={titleId}
                    className="text-display text-balance text-foreground select-none"
                >
                    {title}
                </Heading>
                {subline && (
                    <p className="max-w-2xl text-body text-foreground">
                        {subline}
                    </p>
                )}
                {/*
                 * A new look gives this button a new element (the key).
                 * It lies on a blurred layer of its own, and the owner
                 * saw its words gone after choosing a look from the
                 * footer, with the hero out of sight (13 December 2026).
                 * That could not be made to happen in a headless browser;
                 * an element made afresh has no stale drawing and no
                 * colour change under way to be left behind.
                 */}
                {action && (
                    <Button
                        key={activeTheme.slug}
                        asChild
                        variant="outline"
                        className="mt-4.5 h-auto border-foreground bg-hero-cta px-7.5 py-3.5 text-small font-semibold tracking-eyebrow text-foreground uppercase shadow-none backdrop-blur-xs text-shadow-none hover:bg-hero-cta-hover focus-visible:ring-ring"
                    >
                        <SiteLink href={action.href}>{action.label}</SiteLink>
                    </Button>
                )}
                {children}
            </PageMotion>
        </section>
    );
}
