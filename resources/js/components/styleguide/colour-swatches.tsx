import { TokenReadout } from '@/components/styleguide/token-readout';
import { cn } from '@/lib/utils';

type Swatch = {
    /** Token name without the leading dashes. */
    token: string;
    /** Utility that paints the swatch (listed in full so Tailwind sees it). */
    swatchClassName: string;
    /** Optional pair shown as "Aa" text on the swatch. */
    pair?: { token: string; className: string };
    usage: string;
};

type SwatchGroup = { title: string; swatches: Swatch[] };

const groups: SwatchGroup[] = [
    {
        title: 'Surfaces and text',
        swatches: [
            {
                token: 'background',
                swatchClassName: 'bg-background',
                pair: { token: 'foreground', className: 'text-foreground' },
                usage: 'Page and body text',
            },
            {
                token: 'card',
                swatchClassName: 'bg-card',
                pair: {
                    token: 'card-foreground',
                    className: 'text-card-foreground',
                },
                usage: 'Solid panels and cards',
            },
            {
                token: 'popover',
                swatchClassName: 'bg-popover',
                pair: {
                    token: 'popover-foreground',
                    className: 'text-popover-foreground',
                },
                usage: 'Menus and dialogs',
            },
            {
                token: 'muted',
                swatchClassName: 'bg-muted',
                pair: {
                    token: 'muted-foreground',
                    className: 'text-muted-foreground',
                },
                usage: 'Quiet surfaces; secondary text',
            },
        ],
    },
    {
        title: 'Actions',
        swatches: [
            {
                token: 'primary',
                swatchClassName: 'bg-primary',
                pair: {
                    token: 'primary-foreground',
                    className: 'text-primary-foreground',
                },
                usage: 'Main buttons, current filter',
            },
            {
                token: 'secondary',
                swatchClassName: 'bg-secondary',
                pair: {
                    token: 'secondary-foreground',
                    className: 'text-secondary-foreground',
                },
                usage: 'Quiet buttons, other filters',
            },
            {
                token: 'accent',
                swatchClassName: 'bg-accent',
                pair: {
                    token: 'accent-foreground',
                    className: 'text-accent-foreground',
                },
                usage: 'Hover on ghost and outline buttons',
            },
            {
                token: 'destructive',
                swatchClassName: 'bg-destructive',
                usage: 'Fill behind white text',
            },
            {
                token: 'destructive-foreground',
                swatchClassName: 'bg-destructive-foreground',
                usage: 'Error text on the page',
            },
        ],
    },
    {
        title: 'Lines',
        swatches: [
            {
                token: 'border',
                swatchClassName: 'bg-border',
                usage: 'Dividers and card edges',
            },
            {
                token: 'input',
                swatchClassName: 'bg-input',
                usage: 'Form field edges',
            },
            {
                token: 'ring',
                swatchClassName: 'bg-ring',
                usage: 'Keyboard focus',
            },
        ],
    },
    {
        title: 'Site',
        swatches: [
            {
                token: 'link',
                swatchClassName: 'bg-link',
                usage: 'Text links (text-link)',
            },
            {
                token: 'eyebrow',
                swatchClassName: 'bg-eyebrow',
                usage: 'Small caps labels above headings',
            },
            {
                token: 'glass',
                swatchClassName: 'bg-glass',
                usage: 'Frosted panel fill over scenery',
            },
            {
                token: 'glass-border',
                swatchClassName: 'bg-glass-border',
                usage: 'Frosted panel edge',
            },
            {
                token: 'tile',
                swatchClassName: 'bg-tile',
                usage: 'Artwork tiles on a frosted panel',
            },
            {
                token: 'header',
                swatchClassName: 'bg-header',
                usage: 'Site header fill (may be transparent)',
            },
            {
                token: 'scenery',
                swatchClassName: 'bg-scenery',
                usage: 'Scenery tint, top of the footer',
            },
            {
                token: 'scenery-deep',
                swatchClassName: 'bg-scenery-deep',
                usage: 'Scenery tint, deeper band',
            },
            {
                token: 'ripple',
                swatchClassName: 'bg-ripple',
                usage: 'Water highlight tint',
            },
            {
                token: 'hero-cta',
                swatchClassName: 'bg-hero-cta',
                usage: 'Hero button surface over scenery',
            },
            {
                token: 'hero-cta-hover',
                swatchClassName: 'bg-hero-cta-hover',
                usage: 'Hero button hover surface',
            },
            {
                token: 'footer-veil',
                swatchClassName: 'bg-footer-veil',
                usage: 'Soft footer scrim behind navigation',
            },
        ],
    },
];

function SwatchCard({ swatch }: { swatch: Swatch }) {
    return (
        <li className="flex flex-col gap-2">
            <div
                className={cn(
                    'flex h-20 items-end rounded-tile border p-3',
                    swatch.swatchClassName,
                )}
            >
                {swatch.pair && (
                    <span
                        className={cn(
                            'font-heading text-h3',
                            swatch.pair.className,
                        )}
                    >
                        Aa
                    </span>
                )}
            </div>
            <div className="flex flex-col gap-0.5 text-small">
                <span className="font-semibold">--{swatch.token}</span>
                <TokenReadout
                    property={`--${swatch.token}`}
                    className="text-muted-foreground"
                />
                {swatch.pair && (
                    <>
                        <span className="font-semibold">
                            --{swatch.pair.token}
                        </span>
                        <TokenReadout
                            property={`--${swatch.pair.token}`}
                            className="text-muted-foreground"
                        />
                    </>
                )}
                <span className="text-muted-foreground">{swatch.usage}</span>
            </div>
        </li>
    );
}

export function ColourSwatches() {
    return (
        <div className="flex flex-col gap-10">
            {groups.map((group) => (
                <div key={group.title} className="flex flex-col gap-4">
                    <h3 className="text-h4">{group.title}</h3>
                    <ul className="grid grid-cols-2 gap-6 sm:grid-cols-3 lg:grid-cols-5">
                        {group.swatches.map((swatch) => (
                            <SwatchCard key={swatch.token} swatch={swatch} />
                        ))}
                    </ul>
                </div>
            ))}
        </div>
    );
}

const otherTokens: { token: string; usage: string }[] = [
    { token: 'radius', usage: 'Buttons, fields, badges (rounded-lg/md/sm)' },
    {
        token: 'panel-radius',
        usage: 'Frosted and solid panels (rounded-panel)',
    },
    { token: 'tile-radius', usage: 'Artwork tiles (rounded-tile)' },
    { token: 'glass-blur', usage: 'Frosted panel blur (backdrop-blur-glass)' },
    { token: 'header-blur', usage: 'Header blur (backdrop-blur-header)' },
    {
        token: 'scenery-logo-shadow',
        usage: 'Contour-hugging signature halo over overlay header scenery',
    },
    { token: 'heading-font', usage: 'Headings (font-heading)' },
    { token: 'body-font', usage: 'Everything else (font-body)' },
    { token: 'heading-weight', usage: 'Weight of text-display and text-h1–h4' },
    { token: 'display-size', usage: 'Hero headline size (text-display)' },
];

export function OtherTokens() {
    return (
        <dl className="grid gap-x-8 gap-y-4 text-small sm:grid-cols-[max-content_1fr]">
            {otherTokens.map(({ token, usage }) => (
                <div key={token} className="contents">
                    <dt className="font-semibold">--{token}</dt>
                    <dd className="flex flex-col gap-0.5">
                        <TokenReadout property={`--${token}`} />
                        <span className="text-muted-foreground">{usage}</span>
                    </dd>
                </div>
            ))}
        </dl>
    );
}
