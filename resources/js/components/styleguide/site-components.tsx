import { DollarSign, Layers } from 'lucide-react';
import { useState } from 'react';
import { FilterMenu } from '@/components/filter-menu';
import { ArtworkCard } from '@/components/site/artwork-card';
import { ArtworkImage } from '@/components/site/artwork-image';
import { CategoryCard } from '@/components/site/category-card';
import { FilterPills } from '@/components/site/filter-pills';
import { MasonryGrid } from '@/components/site/masonry-grid';
import { Panel } from '@/components/site/panel';
import { QuoteBlock } from '@/components/site/quote-block';
import { SceneryHero } from '@/components/site/scenery-hero';
import { SceneryImage } from '@/components/site/scenery-image';
import { SectionHeading } from '@/components/site/section-heading';
import { SiteFooter } from '@/components/site/site-footer';
import { SiteHeader } from '@/components/site/site-header';
import { MoreLink, SiteLink } from '@/components/site/site-link';
import { TurnItOver } from '@/components/site/turn-it-over';
import {
    placeholderImages,
    sampleArtworks,
    sampleCategories,
    sampleSiteName,
    sampleTotal,
} from '@/components/styleguide/sample-content';
import { selectSiteTheme } from '@/lib/site-theme';
import { useOwnPage } from '@/motion';
import type { SiteNavLink } from '@/types';

/*
 * Styleguide sections for the public-site components
 * (resources/js/components/site/). Each takes no props; see sections.ts.
 */

const demoNav: SiteNavLink[] = [
    { label: 'Home', href: '#site-header', current: true },
    { label: 'Gallery', href: '#gallery' },
    { label: 'About', href: '#quote-block' },
    { label: 'Contact', href: '#site-footer' },
];

function Caption({ children }: { children: string }) {
    return <p className="text-small text-muted-foreground">{children}</p>;
}

export function SiteHeaderDemo() {
    return (
        <div className="flex flex-col gap-8">
            <div className="flex flex-col gap-3">
                <div className="relative isolate h-56 overflow-hidden rounded-panel">
                    <SceneryImage
                        file="hero.webp"
                        className="absolute inset-0 -z-10 size-full object-cover object-center"
                    />
                    <SiteHeader siteName={sampleSiteName} links={demoNav} />
                </div>
                <Caption>
                    variant=&quot;overlay&quot; (default), over the scenery.
                    Below md the links move into a menu sheet.
                </Caption>
            </div>
            <div className="flex flex-col gap-3">
                <div className="overflow-hidden rounded-panel border">
                    <SiteHeader
                        siteName={sampleSiteName}
                        links={demoNav}
                        variant="solid"
                    />
                </div>
                <Caption>
                    variant=&quot;solid&quot;, for pages without a hero.
                </Caption>
            </div>
        </div>
    );
}

export function SceneryHeroDemo() {
    return (
        <div className="overflow-hidden rounded-panel">
            <SceneryHero
                level={3}
                priority={false}
                eyebrow="Placeholder tagline · objects · paintings"
                title="A sample headline over the scenery"
                subline="An optional line of body text under the headline."
                action={{ label: 'Enter the gallery', href: '#gallery' }}
            />
        </div>
    );
}

export function PanelDemo() {
    return (
        <div className="flex flex-col gap-8">
            <div className="relative isolate overflow-hidden rounded-panel p-4 sm:p-10">
                <SceneryImage
                    file="hero.webp"
                    className="absolute inset-0 -z-10 size-full object-cover object-center"
                />
                <Panel className="pt-24 sm:pt-32">
                    <SectionHeading
                        level={3}
                        eyebrow="variant=glass"
                        title="Frosted, over scenery"
                        lead="Uses the glass, glass-border and glass-blur tokens."
                    />
                </Panel>
            </div>
            <Panel variant="solid">
                <SectionHeading
                    level={3}
                    eyebrow="variant=solid"
                    title="An opaque card"
                    lead="Uses card and border, for panels on the plain page."
                />
            </Panel>
        </div>
    );
}

export function SectionHeadingDemo() {
    return (
        <div className="grid gap-12 lg:grid-cols-2">
            <div className="flex flex-col gap-4">
                <SectionHeading
                    level={3}
                    size={2}
                    eyebrow="Eyebrow"
                    title="Heading with eyebrow and lead"
                    lead="A sentence or two of lead text in the muted colour. Every part but the title is optional."
                />
                <MoreLink href="#section-heading">MoreLink after it</MoreLink>
            </div>
            <SectionHeading
                level={3}
                size={2}
                align="center"
                title="Centred, title only"
            />
        </div>
    );
}

export function FilterPillsDemo() {
    const [value, setValue] = useState('all');
    const options = [
        { value: 'all', label: 'All', count: sampleTotal },
        ...sampleCategories.map((category) => ({
            value: category.value,
            label: category.label,
            count: category.count,
        })),
    ];

    return (
        <div className="flex flex-col gap-8">
            <div className="flex flex-col gap-3">
                <FilterPills
                    label="Filter by category"
                    options={options}
                    value={value}
                    onValueChange={setValue}
                />
                <Caption>
                    {`Radio group (controlled): Tab in, then arrow keys. Selected: ${value}.`}
                </Caption>
            </div>
            <div className="flex flex-col gap-3">
                <FilterPills
                    label="Gallery categories"
                    value="stones"
                    options={options.map((option) => ({
                        ...option,
                        href: `#filter-pills`,
                    }))}
                />
                <Caption>
                    Links (every option has an href): a navigation, the current
                    one marked aria-current.
                </Caption>
            </div>
        </div>
    );
}

export function FilterMenuDemo() {
    const options = [
        { value: 'all', label: 'All', count: sampleTotal },
        ...sampleCategories.map((category) => ({
            value: category.value,
            label: category.label,
            count: category.count,
        })),
    ].map((option) => ({ ...option, href: '#filter-menu' }));

    return (
        <div className="flex flex-col gap-3">
            <div
                role="group"
                aria-label="Sample filters"
                className="flex flex-wrap items-center gap-2"
            >
                <FilterMenu
                    label="Collection"
                    icon={Layers}
                    options={options}
                    value="stones"
                    link={SiteLink}
                />
                <FilterMenu
                    label="Purchasing"
                    icon={DollarSign}
                    value="all"
                    link={SiteLink}
                    options={[
                        { value: 'all', label: 'All', href: '#filter-menu' },
                        {
                            value: 'for-sale',
                            label: 'For sale',
                            href: '#filter-menu',
                        },
                        {
                            value: 'prints',
                            label: 'Has prints',
                            href: '#filter-menu',
                        },
                    ]}
                />
            </div>
            <Caption>
                A filter that is on is filled and shows its choice; one that is
                off is its icon alone. Each opens a menu of links.
            </Caption>
        </div>
    );
}

export function ArtworkCardDemo() {
    const [full, , minimal, , , , , , linked] = sampleArtworks;

    return (
        <div className="grid items-start gap-6 sm:grid-cols-2 lg:grid-cols-5">
            <div className="flex flex-col gap-3">
                <ArtworkCard {...full} />
                <Caption>Every detail: meta, the original and prints.</Caption>
            </div>
            <div className="flex flex-col gap-3">
                <ArtworkCard image={minimal.image} title={minimal.title} />
                <Caption>Title only: nothing else is known.</Caption>
            </div>
            <div className="flex flex-col gap-3">
                <ArtworkCard {...linked} href="#artwork-card" />
                <Caption>With href: the whole card is one link.</Caption>
            </div>
            <div className="flex flex-col gap-3">
                <ArtworkCard
                    {...linked}
                    href="#artwork-card"
                    photos={[
                        placeholderImages.stoneRound,
                        placeholderImages.stoneWide,
                    ].map((photo) => ({
                        ...photo,
                        srcSet: `${photo.src} ${photo.width}w`,
                    }))}
                />
                <Caption>
                    With photos: a dot for each, by click, drag or arrow keys;
                    the others cover the first one&apos;s frame.
                </Caption>
            </div>
            <div className="flex flex-col gap-3">
                <ArtworkCard {...sampleArtworks[3]} surface="plain" />
                <Caption>
                    surface=&quot;plain&quot;, straight on the page.
                </Caption>
            </div>
        </div>
    );
}

export function GalleryDemo() {
    const [category, setCategory] = useState('all');
    const shown = sampleArtworks.filter(
        (artwork) => category === 'all' || artwork.category === category,
    );

    return (
        <Panel className="flex flex-col gap-8 sm:p-8 lg:p-12">
            <div className="flex flex-wrap items-center justify-between gap-6">
                <h3 className="text-h2">Gallery</h3>
                <FilterPills
                    label="Filter by category"
                    value={category}
                    onValueChange={setCategory}
                    options={[
                        { value: 'all', label: 'All', count: sampleTotal },
                        ...sampleCategories.map((option) => ({
                            value: option.value,
                            label: option.label,
                            count: option.count,
                        })),
                    ]}
                />
            </div>
            <MasonryGrid aria-label="Artworks">
                {shown.map((artwork) => (
                    <ArtworkCard
                        key={artwork.id}
                        {...artwork}
                        href="#gallery"
                    />
                ))}
            </MasonryGrid>
        </Panel>
    );
}

export function CategoryCardsDemo() {
    return (
        <ul className="grid gap-10 sm:grid-cols-3">
            {sampleCategories.map((category, index) => (
                <li key={category.value} className="flex justify-center">
                    <CategoryCard
                        name={category.name}
                        count={category.count}
                        href="#category-cards"
                        shape={index as 0 | 1 | 2}
                        illustration={
                            <ArtworkImage
                                fit="contain"
                                image={{ ...category.image, alt: '' }}
                            />
                        }
                        className="w-full"
                    />
                </li>
            ))}
        </ul>
    );
}

export function TurnItOverDemo() {
    return (
        <div className="grid gap-10 lg:grid-cols-2">
            <div className="flex flex-col gap-3">
                <TurnItOver
                    front={{
                        image: placeholderImages.stoneFront,
                        label: 'Front',
                    }}
                    reverse={{
                        image: placeholderImages.stoneReverse,
                        label: 'Reverse',
                    }}
                />
                <Caption>With room: side by side.</Caption>
            </div>
            <div className="flex max-w-xs flex-col gap-3">
                <TurnItOver
                    front={{
                        image: placeholderImages.stoneFront,
                        label: 'Front',
                    }}
                    reverse={{
                        image: placeholderImages.stoneReverse,
                        label: 'Reverse',
                    }}
                />
                <Caption>Narrow: one face at a time, with a toggle.</Caption>
            </div>
        </div>
    );
}

export function QuoteBlockDemo() {
    return (
        <div className="flex flex-col gap-12">
            <QuoteBlock>
                [A few words from the artist about the places and creatures she
                paints. Placeholder.]
            </QuoteBlock>
            <QuoteBlock align="start" cite="Placeholder attribution">
                A left-aligned quote with an attribution line.
            </QuoteBlock>
        </div>
    );
}

export function SiteFooterDemo() {
    const { theme, siteThemes } = useOwnPage().props;

    return (
        <div className="flex flex-col gap-10">
            <div className="flex flex-col gap-3">
                <div className="overflow-hidden rounded-panel">
                    <SiteFooter
                        siteName={sampleSiteName}
                        links={demoNav.slice(1)}
                        themes={siteThemes}
                        activeTheme={theme.slug}
                        onSelectTheme={(slug) =>
                            selectSiteTheme(slug, theme.slug)
                        }
                    />
                </div>
                <Caption>scenery=&quot;shoreline&quot; (default).</Caption>
            </div>
            <div className="flex flex-col gap-3">
                <div className="overflow-hidden rounded-panel border">
                    <SiteFooter
                        siteName={sampleSiteName}
                        links={demoNav.slice(1)}
                        scenery="quiet"
                        themes={siteThemes}
                        activeTheme={theme.slug}
                        onSelectTheme={(slug) =>
                            selectSiteTheme(slug, theme.slug)
                        }
                    />
                </div>
                <Caption>
                    scenery=&quot;quiet&quot; (content-page colophon shoreline).
                </Caption>
            </div>
        </div>
    );
}
