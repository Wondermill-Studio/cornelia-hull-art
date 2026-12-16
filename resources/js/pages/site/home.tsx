import { CollectionCards } from '@/components/site/collection-cards';
import type { HomeCollection } from '@/components/site/collection-cards';
import { FeaturedPieces } from '@/components/site/featured-pieces';
import { Panel } from '@/components/site/panel';
import { QuoteBlock } from '@/components/site/quote-block';
import { SceneryHero } from '@/components/site/scenery-hero';
import { SectionHeading } from '@/components/site/section-heading';
import { MoreLink } from '@/components/site/site-link';
import { TurnItOver } from '@/components/site/turn-it-over';
import { publicPage } from '@/layouts/public-layout';
import { useActiveSiteHeadline } from '@/lib/site-theme';
import { cn } from '@/lib/utils';
import { PageMotion } from '@/motion';
import type { FeaturedPiece, PublicImage, PublicPageProps } from '@/types';

/**
 * The width a face of "Turn it over" (TurnItOver) is drawn at, by the width
 * of the window, for its `sizes`: two squares of one size side by side from 28rem of their own space, one at a time
 * in less. Their space is the window less the section's and the panel's
 * padding and border and, from `lg`, seven of the panel's twelve columns;
 * the panel is never wider than 84rem, which it reaches in a window of
 * 1536 pixels. Between 1024 and 1124 pixels those seven columns are under
 * 28rem, so one face shows there. The square's width: ArtworkThumbnail
 * widens it for a photograph wider than the square.
 */
const faceSizes = [
    '(min-width: 1536px) 332px',
    '(min-width: 1125px) calc((100vw - 850px) * 7 / 24 + 132px)',
    '(min-width: 1024px) calc((100vw - 850px) * 7 / 12 + 288px)',
    '(min-width: 640px) calc((100vw - 186px) / 2)',
    '(min-width: 522px) calc((100vw - 98px) / 2)',
    'calc(100vw - 74px)',
].join(', ');

type HomeProps = PublicPageProps & {
    hero: {
        eyebrow?: string;
        headline: string;
        text?: string;
        galleryHref: string;
    };
    featured: { pieces: FeaturedPiece[] } | null;
    collections: HomeCollection[];
    turnItOver: {
        title: string;
        href: string;
        summary?: string;
        /** Each with the link that opens the piece at that photograph. */
        front: PublicImage & { label: string; href: string };
        reverse: PublicImage & { label: string; href: string };
    } | null;
    about: {
        title: string;
        quote?: string;
        text?: string;
        href: string;
        contactHref?: string;
    } | null;
};

/**
 * The home page: the approved composition of /styleguide/home with her
 * headline and the catalog. Each section is there only when it has
 * something to show: a new site with no public pieces shows the hero, the
 * About teaser if her About page is on the site, and the footer.
 */
export default function Home({
    hero,
    featured,
    collections,
    turnItOver,
    about,
}: HomeProps) {
    const headline = useActiveSiteHeadline(hero.headline);

    return (
        <>
            <SceneryHero
                bleedBottom
                eyebrow={hero.eyebrow}
                title={headline}
                subline={
                    hero.text ? (
                        <span className="whitespace-pre-line">{hero.text}</span>
                    ) : undefined
                }
                action={{ label: 'Enter the gallery', href: hero.galleryHref }}
            />

            <PageMotion order={1} className="relative z-10">
                {featured && (
                    <div className="relative z-10 -mt-14 px-4 sm:px-10 lg:px-24">
                        <FeaturedPieces pieces={featured.pieces} />
                    </div>
                )}

                {collections.length > 0 && (
                    <section
                        aria-labelledby="collections-title"
                        className="flex flex-col items-center gap-9 px-5 pt-20 pb-16 sm:px-10 lg:px-20 lg:pt-28 lg:pb-22"
                    >
                        <SectionHeading
                            id="collections-title"
                            title="Find your way in"
                            align="center"
                        />
                        <CollectionCards collections={collections} />
                    </section>
                )}

                {turnItOver && (
                    <div
                        className={cn(
                            'px-4 sm:px-10 lg:px-24',
                            collections.length === 0 && 'pt-20 lg:pt-28',
                        )}
                    >
                        <Panel
                            variant="solid"
                            asChild
                            className="mx-auto max-w-[84rem]"
                        >
                            <section
                                aria-labelledby="turn-title"
                                className="grid gap-10 lg:grid-cols-12 lg:items-center lg:gap-12 lg:p-16"
                            >
                                <div className="flex flex-col gap-4 lg:col-span-5">
                                    <SectionHeading
                                        id="turn-title"
                                        eyebrow="From the worktable"
                                        title="Turn it over"
                                        lead={turnItOver.summary}
                                    />
                                    <MoreLink href={turnItOver.href}>
                                        See {turnItOver.title}
                                    </MoreLink>
                                </div>
                                <TurnItOver
                                    className="lg:order-first lg:col-span-7"
                                    label={`Show a side of ${turnItOver.title}`}
                                    title={turnItOver.title}
                                    front={{
                                        image: {
                                            ...turnItOver.front,
                                            sizes: faceSizes,
                                        },
                                        label: turnItOver.front.label,
                                        href: turnItOver.front.href,
                                    }}
                                    reverse={{
                                        image: {
                                            ...turnItOver.reverse,
                                            sizes: faceSizes,
                                        },
                                        label: turnItOver.reverse.label,
                                        href: turnItOver.reverse.href,
                                    }}
                                />
                            </section>
                        </Panel>
                    </div>
                )}

                {about && (
                    <section
                        aria-labelledby="about-title"
                        className="flex flex-col items-center gap-5 px-5 pt-24 pb-8 text-center sm:px-10 lg:pt-30"
                    >
                        <SectionHeading
                            id="about-title"
                            title={about.title}
                            align="center"
                        />
                        {about.quote && <QuoteBlock>{about.quote}</QuoteBlock>}
                        {about.text && (
                            <p className="max-w-2xl text-body text-muted-foreground">
                                {about.text}
                            </p>
                        )}
                        <div className="flex flex-wrap justify-center gap-x-7 gap-y-2">
                            <MoreLink href={about.href}>Her story</MoreLink>
                            {about.contactHref && (
                                <MoreLink href={about.contactHref}>
                                    Contact
                                </MoreLink>
                            )}
                        </div>
                    </section>
                )}
            </PageMotion>
        </>
    );
}

/*
 * The hero's scenery stays in place between here and the gallery; the
 * headline and then the rest of the page rise into view, and sink away on
 * leaving, as on the approved boards (docs/motion.md).
 */
Home.layout = publicPage({
    header: 'overlay',
    scenery: {},
    transition: {
        preset: 'rise',
        enter: { distance: 'lg' },
        scope: 'parts',
    },
});
