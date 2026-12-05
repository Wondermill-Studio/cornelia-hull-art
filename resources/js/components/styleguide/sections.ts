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
import { RichTextDemo } from '@/components/rich-text';
import { GlassPanel, Scenery } from '@/components/styleguide/surfaces';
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
        description: 'The theme’s hero.svg behind a header and a glass panel.',
        component: GlassPanel,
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
    // Append new sections here.
];
