import { ArtworkImage } from '@/components/site/artwork-image';
import { CategoryCard } from '@/components/site/category-card';
import { Panel } from '@/components/site/panel';
import { QuoteBlock } from '@/components/site/quote-block';
import { SceneryHero } from '@/components/site/scenery-hero';
import { SectionHeading } from '@/components/site/section-heading';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { TurnItOver } from '@/components/site/turn-it-over';
import { publicPage } from '@/layouts/public-layout';
import { useActiveSiteHeadline } from '@/lib/site-theme';
import { cn } from '@/lib/utils';
import { PageMotion } from '@/motion';
import type { PieceCard, PublicImage, PublicPageProps } from '@/types';

type HomeProps = PublicPageProps & {
    hero: {
        eyebrow?: string;
        headline: string;
        text?: string;
        galleryHref: string;
    };
    featured: { lead: PieceCard; pieces: PieceCard[] } | null;
    collections: {
        name: string;
        href: string;
        count: number;
        image?: PublicImage;
    }[];
    turnItOver: {
        title: string;
        href: string;
        summary?: string;
        front: PublicImage & { label: string };
        reverse: PublicImage & { label: string };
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
                        <Panel asChild className="mx-auto max-w-[84rem]">
                            <section
                                aria-labelledby="featured-title"
                                className="grid gap-8 lg:grid-cols-12 lg:items-center lg:gap-10"
                            >
                                <div className="flex flex-col gap-4 lg:col-span-4">
                                    <SectionHeading
                                        id="featured-title"
                                        eyebrow="Featured"
                                        title={featured.lead.title}
                                        lead={featured.lead.summary}
                                    />
                                    <MoreLink href={featured.lead.href}>
                                        View the piece
                                    </MoreLink>
                                </div>
                                {/*
                                 * Side by side from tablets up, as on the boards.
                                 * On a phone a column is about a third of 300px,
                                 * where a wide piece would be a sliver: there
                                 * the pieces stand one above the other, each the
                                 * full width, still whole and at its own shape.
                                 */}
                                <ul
                                    className={cn(
                                        'grid grid-cols-1 items-end gap-6 sm:gap-7 lg:col-span-8',
                                        featured.pieces.length === 2
                                            ? 'sm:grid-cols-2'
                                            : featured.pieces.length > 2 &&
                                                  'sm:grid-cols-3',
                                    )}
                                >
                                    {featured.pieces.map((piece, index) => (
                                        <li key={piece.slug}>
                                            <SiteLink
                                                href={piece.href}
                                                className={cn(
                                                    'block rounded-tile',
                                                    focusRing,
                                                )}
                                            >
                                                <ArtworkImage
                                                    image={{
                                                        ...piece.image,
                                                        sizes: '(min-width: 1024px) 22vw, (min-width: 640px) 30vw, 90vw',
                                                    }}
                                                    loading={
                                                        index === 0
                                                            ? 'eager'
                                                            : 'lazy'
                                                    }
                                                    maxHeight="min(28rem, 70svh)"
                                                />
                                            </SiteLink>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        </Panel>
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
                        <ul
                            className={cn(
                                'grid w-full max-w-7xl gap-10 sm:gap-6',
                                collections.length === 1
                                    ? 'sm:grid-cols-1'
                                    : collections.length === 2
                                      ? 'sm:grid-cols-2'
                                      : 'sm:grid-cols-3',
                            )}
                        >
                            {collections.map((collection, index) => (
                                <li
                                    key={collection.href}
                                    className="flex justify-center"
                                >
                                    <CategoryCard
                                        name={collection.name}
                                        count={collection.count}
                                        href={collection.href}
                                        shape={(index % 3) as 0 | 1 | 2}
                                        illustration={
                                            collection.image ? (
                                                <ArtworkImage
                                                    fit="contain"
                                                    image={{
                                                        ...collection.image,
                                                        alt: '',
                                                        sizes: '(min-width: 640px) 16rem, 60vw',
                                                    }}
                                                />
                                            ) : undefined
                                        }
                                        className="w-full max-w-75"
                                    />
                                </li>
                            ))}
                        </ul>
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
                                    front={{
                                        image: {
                                            ...turnItOver.front,
                                            sizes: '(min-width: 1024px) 26vw, 90vw',
                                        },
                                        label: turnItOver.front.label,
                                    }}
                                    reverse={{
                                        image: {
                                            ...turnItOver.reverse,
                                            sizes: '(min-width: 1024px) 22vw, 90vw',
                                        },
                                        label: turnItOver.reverse.label,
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
