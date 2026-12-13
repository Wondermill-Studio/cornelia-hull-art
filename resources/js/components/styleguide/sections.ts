import {
    ColourSwatches,
    OtherTokens,
} from '@/components/styleguide/colour-swatches';
import {
    Badges,
    Buttons,
    CardSample,
    FormControls,
} from '@/components/styleguide/controls';
// Not from '@/components/rich-text': the index also exports the editor
// itself, and the demo loads that lazily.
import { RichTextDemo } from '@/components/rich-text/rich-text-demo';
import { MotionReference } from '@/components/styleguide/motion-reference';
import {
    ArtworkCardDemo,
    CategoryCardsDemo,
    FilterMenuDemo,
    FilterPillsDemo,
    GalleryDemo,
    PanelDemo,
    QuoteBlockDemo,
    SceneryHeroDemo,
    SectionHeadingDemo,
    SiteFooterDemo,
    SiteHeaderDemo,
    TurnItOverDemo,
} from '@/components/styleguide/site-components';
import { GlassOverScenery, Scenery } from '@/components/styleguide/surfaces';
import { TypeScale } from '@/components/styleguide/type-scale';
import type { StyleguideSection } from '@/components/styleguide/types';

export type { StyleguideSection } from '@/components/styleguide/types';

/**
 * The sections of /styleguide, in page order.
 *
 * ┌─ ADDING A SECTION ──────────────────────────────────────────────────┐
 * │ Write a component that takes no props and uses token utilities     │
 * │ only, then append `{ id, title, component }` to the end of this    │
 * │ list. The page renders it inside the active theme, adds it to the  │
 * │ contents list and gives it an anchor (#id).                        │
 * └─────────────────────────────────────────────────────────────────────┘
 */
export const styleguideSections: StyleguideSection[] = [
    {
        id: 'colours',
        title: 'Colours',
        description: 'Every colour token, as the active theme sets it.',
        component: ColourSwatches,
    },
    {
        id: 'other-tokens',
        title: 'Shape and type tokens',
        component: OtherTokens,
    },
    {
        id: 'type-scale',
        title: 'Type scale',
        description:
            'Headings use the theme’s heading font; everything else its body font.',
        component: TypeScale,
    },
    {
        id: 'buttons',
        title: 'Buttons',
        component: Buttons,
    },
    {
        id: 'form-controls',
        title: 'Form controls',
        component: FormControls,
    },
    {
        id: 'badges',
        title: 'Badges',
        component: Badges,
    },
    {
        id: 'card',
        title: 'Card',
        component: CardSample,
    },
    {
        id: 'glass',
        title: 'Frosted glass over scenery',
        description:
            'The theme’s hero.webp behind the site header and a glass Panel.',
        component: GlassOverScenery,
    },
    {
        id: 'scenery',
        title: 'Scenery',
        component: Scenery,
    },
    {
        id: 'rich-text',
        title: 'Rich text editor',
        description:
            'The one editor used for listings and pages, with its read-only renderer.',
        component: RichTextDemo,
    },
    {
        id: 'site-header',
        title: 'Site header',
        description:
            'SiteHeader: artist signature mark and main navigation; a menu sheet on small screens.',
        component: SiteHeaderDemo,
    },
    {
        id: 'scenery-hero',
        title: 'Scenery hero',
        description:
            'SceneryHero: the theme’s hero.webp with the display headline.',
        component: SceneryHeroDemo,
    },
    {
        id: 'panel',
        title: 'Panel',
        description: 'Panel: frosted glass over scenery, or a solid card.',
        component: PanelDemo,
    },
    {
        id: 'section-heading',
        title: 'Section heading',
        description: 'SectionHeading with Eyebrow, and MoreLink.',
        component: SectionHeadingDemo,
    },
    {
        id: 'filter-pills',
        title: 'Filter pills',
        description: 'FilterPills: one choice, as a radio group or as links.',
        component: FilterPillsDemo,
    },
    {
        id: 'filter-menu',
        title: 'Filter menu',
        description:
            'FilterMenu: one filter as an icon button that opens a menu of links.',
        component: FilterMenuDemo,
    },
    {
        id: 'artwork-card',
        title: 'Artwork card',
        description:
            'ArtworkCard: the whole image; details only when known. Given more photographs, they can be gone through inside the card, covering the first one’s frame.',
        component: ArtworkCardDemo,
    },
    {
        id: 'gallery',
        title: 'Masonry gallery',
        description:
            'MasonryGrid of ArtworkCards with FilterPills, in a glass Panel.',
        component: GalleryDemo,
    },
    {
        id: 'category-cards',
        title: 'Category cards',
        description: 'CategoryCard: “Find your way in”.',
        component: CategoryCardsDemo,
    },
    {
        id: 'turn-it-over',
        title: 'Turn it over',
        description: 'TurnItOver: the front and reverse of one piece.',
        component: TurnItOverDemo,
    },
    {
        id: 'quote-block',
        title: 'Quote',
        description: 'QuoteBlock, as on the About teaser.',
        component: QuoteBlockDemo,
    },
    {
        id: 'site-footer',
        title: 'Site footer',
        description:
            'SiteFooter: full shoreline and quiet content-page colophon, links, copyright.',
        component: SiteFooterDemo,
    },
    {
        id: 'motion',
        title: 'Motion',
        description:
            'The motion tokens, every named preset, and a playground for trying other values (docs/motion.md).',
        component: MotionReference,
    },
    // Append new sections here.
];
