import { Head } from '@inertiajs/react';
import { ArtworkImage } from '@/components/site/artwork-image';
import { CategoryCard } from '@/components/site/category-card';
import { FeaturedPieces } from '@/components/site/featured-pieces';
import type { FeaturedPieceData } from '@/components/site/featured-pieces';
import { Panel } from '@/components/site/panel';
import { QuoteBlock } from '@/components/site/quote-block';
import { SceneryHero } from '@/components/site/scenery-hero';
import { SectionHeading } from '@/components/site/section-heading';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { TurnItOver } from '@/components/site/turn-it-over';
import {
    placeholderImages,
    sampleArtworks,
    sampleCategories,
    sampleSiteName,
} from '@/components/styleguide/sample-content';
import type { SampleArtwork } from '@/components/styleguide/sample-content';
import SiteLayout from '@/layouts/site-layout';
import { cn } from '@/lib/utils';
import { useOwnPage } from '@/motion';
import { styleguide } from '@/routes';
import { home as styleguideHome } from '@/routes/styleguide';
import type { SiteNavLink, ThemeScheme } from '@/types';

type ThemeOption = {
    slug: string;
    name: string;
    scheme: ThemeScheme;
    description: string;
};

/**
 * Review strip above the page: what this is, the theme switcher (plain
 * links, so a switch reloads the page with the theme's stylesheet) and a
 * way back to the styleguide.
 */
function ReviewBar({
    themes,
    current,
}: {
    themes: ThemeOption[];
    current: string;
}) {
    return (
        <div className="flex flex-wrap items-center gap-x-6 gap-y-2 border-b bg-background px-5 py-2.5 text-small sm:px-10 lg:px-20">
            <p className="font-semibold">
                Home layout sample · placeholder content · not in production
            </p>
            <nav aria-label="Themes">
                <ul className="flex flex-wrap gap-x-4 gap-y-1">
                    {themes.map((option) => (
                        <li key={option.slug}>
                            <SiteLink
                                native
                                href={styleguideHome.url({
                                    query: { theme: option.slug },
                                })}
                                aria-current={
                                    option.slug === current ? 'page' : undefined
                                }
                                className={cn(
                                    'text-link underline-offset-4 hover:underline aria-[current=page]:font-semibold aria-[current=page]:text-foreground',
                                    focusRing,
                                )}
                            >
                                {option.name}
                            </SiteLink>
                        </li>
                    ))}
                </ul>
            </nav>
            <MoreLink
                href={styleguide.url({ query: { theme: current } })}
                className="text-small"
            >
                Styleguide
            </MoreLink>
        </div>
    );
}

export default function StyleguideHome({ themes }: { themes: ThemeOption[] }) {
    const { props, url } = useOwnPage();
    const { theme } = props;
    const query = { query: { theme: theme.slug } };
    const galleryHref = `${styleguide.url(query)}#gallery`;
    // For the browser tests of the header: `?nav=full` gives the longest
    // navigation the site itself can have, and `?cart=2` a cart holding
    // that many things.
    const asked = new URLSearchParams(url.split('?')[1] ?? '');
    const inCart = Number(asked.get('cart') ?? 0);

    const nav: SiteNavLink[] = [
        { label: 'Home', href: styleguideHome.url(query) },
        { label: 'Gallery', href: galleryHref },
        ...(asked.get('nav') === 'full'
            ? [
                  { label: 'Made to order', href: '#made-to-order' },
                  { label: 'Commissions', href: '#commissions' },
                  { label: 'Artist Bio', href: '#about' },
              ]
            : [{ label: 'About', href: '#about' }]),
        { label: 'Contact', href: '#contact' },
        ...(inCart > 0
            ? [{ label: `Cart (${inCart})`, href: '#cart', count: inCart }]
            : []),
    ];

    // Several, of different shapes, with descriptions of different lengths
    // or none and some with something to buy: the section keeps one size
    // whichever is chosen.
    const featuredPiece = (
        { id, title, image, original, print }: SampleArtwork,
        summary?: string,
    ): FeaturedPieceData => ({
        slug: `sample-${id}`,
        href: galleryHref,
        title,
        summary,
        original,
        print,
        image,
        picture: image,
    });
    const featured = [
        featuredPiece(
            sampleArtworks[1],
            'Placeholder description of the featured piece, two sentences or so long. It says where the scene is and what it is painted on.',
        ),
        featuredPiece(sampleArtworks[0]),
        featuredPiece(sampleArtworks[6], 'A second placeholder sentence.'),
        featuredPiece(
            sampleArtworks[2],
            'The longest placeholder description, of three sentences and some sixty words, as long as she is likely to write for a piece on the home page. It says where the scene is, what it is painted on and how the piece came about. The last sentence is there so that the words reach as far down their column as they ever will.',
        ),
        featuredPiece(sampleArtworks[5]),
    ];

    return (
        <>
            <Head title={`Home sample · ${theme.name}`} />
            <SiteLayout
                siteName={sampleSiteName}
                homeHref={styleguideHome.url(query)}
                nav={nav}
                footerLinks={nav
                    .slice(1)
                    .filter((link) => link.count === undefined)}
                notice={<ReviewBar themes={themes} current={theme.slug} />}
            >
                <SceneryHero
                    bleedBottom
                    eyebrow="Placeholder tagline · objects · paintings"
                    title="A sample headline, painted on stone"
                    action={{ label: 'Enter the gallery', href: galleryHref }}
                />

                <div className="relative z-10 -mt-14 px-4 sm:px-10 lg:px-24">
                    <FeaturedPieces pieces={featured} />
                </div>

                <section
                    aria-labelledby="categories-title"
                    className="flex flex-col items-center gap-9 px-5 pt-20 pb-16 sm:px-10 lg:px-20 lg:pt-28 lg:pb-22"
                >
                    <SectionHeading
                        id="categories-title"
                        title="Find your way in"
                        align="center"
                    />
                    <ul className="grid w-full max-w-7xl gap-10 sm:grid-cols-3 sm:gap-6">
                        {sampleCategories.map((category, index) => (
                            <li
                                key={category.value}
                                className="flex justify-center sm:first:justify-start sm:last:justify-end"
                            >
                                <CategoryCard
                                    name={category.name}
                                    count={category.count}
                                    href={galleryHref}
                                    shape={index as 0 | 1 | 2}
                                    illustration={
                                        <ArtworkImage
                                            fit="contain"
                                            image={{
                                                ...category.image,
                                                alt: '',
                                            }}
                                        />
                                    }
                                    className="w-full max-w-75"
                                />
                            </li>
                        ))}
                    </ul>
                </section>

                <div className="px-4 sm:px-10 lg:px-24">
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
                                    lead="Placeholder: one scene on the front, another on the reverse. Many pieces hold more than one."
                                />
                                <MoreLink href={galleryHref}>
                                    See the sample piece
                                </MoreLink>
                            </div>
                            <TurnItOver
                                className="lg:order-first lg:col-span-7"
                                front={{
                                    image: placeholderImages.stoneFront,
                                    label: 'Front',
                                }}
                                reverse={{
                                    image: placeholderImages.stoneReverse,
                                    label: 'Reverse',
                                }}
                            />
                        </section>
                    </Panel>
                </div>

                <section
                    id="about"
                    aria-labelledby="about-title"
                    className="flex scroll-mt-8 flex-col items-center gap-5 px-5 pt-24 pb-8 text-center sm:px-10 lg:pt-30"
                >
                    <SectionHeading
                        id="about-title"
                        title="About the artist"
                        align="center"
                    />
                    <QuoteBlock>
                        [A few words from the artist about the places and
                        creatures she paints. Placeholder.]
                    </QuoteBlock>
                    <p className="max-w-2xl text-body text-muted-foreground">
                        [Short biography in her own words. Placeholder.]
                    </p>
                    <div
                        id="contact"
                        className="flex scroll-mt-8 flex-wrap justify-center gap-x-7 gap-y-2"
                    >
                        <MoreLink href="#about">Her story</MoreLink>
                        <MoreLink href="#contact">Contact</MoreLink>
                    </div>
                </section>
            </SiteLayout>
        </>
    );
}
