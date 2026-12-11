import { Head } from '@inertiajs/react';
import { FeaturedPieces } from '@/components/site/featured-pieces';
import type { FeaturedPieceData } from '@/components/site/featured-pieces';
import { SectionHeading } from '@/components/site/section-heading';
import { focusRing, SiteLink } from '@/components/site/site-link';
import {
    placeholderImages,
    sampleSiteName,
} from '@/components/styleguide/sample-content';
import SiteLayout from '@/layouts/site-layout';
import { cn } from '@/lib/utils';
import { useOwnPage } from '@/motion';
import type { ArtworkImageData } from '@/types';

/*
 * EXPERIMENT, not in production (the design audit's AU-42, `D-240`): the
 * home page's featured panel below the desktop layout, as it is today (A)
 * beside an arrangement with the picker above the picture and a panel
 * that follows the shown piece (B: `FeaturedPieces narrow="adaptive"`).
 * For the owner to judge by eye on a phone and a tablet. Nothing on the
 * site uses B. When he has decided, this page, its route, its tests, the
 * `narrow` prop and public/placeholders/painting-panorama.svg are either
 * adopted properly or removed together.
 */

const path = '/styleguide/featured-comparison';

/** The placeholders are small drawings: as large as a photograph is. */
const large = (image: ArtworkImageData): ArtworkImageData => ({
    ...image,
    width: image.width * 3,
    height: image.height * 3,
});

const panorama: ArtworkImageData = {
    src: '/placeholders/painting-panorama.svg',
    width: 900,
    height: 300,
    alt: 'Placeholder: a very wide painting',
};

const short = 'A placeholder sentence about the piece.';
const medium =
    'Placeholder description of the featured piece, two sentences or so long. It says where the scene is and what it is painted on.';
const long =
    'The longest placeholder description, of three sentences and some sixty words, as long as she is likely to write for a piece on the home page. It says where the scene is, what it is painted on and how the piece came about. The last sentence is there so that the words reach as far down their column as they ever will.';

type SampleSet = {
    name: string;
    says: string;
    pieces: [title: string, image: ArtworkImageData, summary?: string][];
};

const {
    paintingPortrait,
    egg,
    stoneTall,
    stoneWide,
    paintingLandscape,
    paintingWide,
    stoneRound,
    sandDollar,
} = placeholderImages;

const sets: Record<string, SampleSet> = {
    portrait: {
        name: 'All upright',
        says: 'Three upright pieces, as the three featured today are.',
        pieces: [
            ['Upright painting', paintingPortrait, medium],
            ['Painted egg', egg, short],
            ['Tall stone', stoneTall, long],
        ],
    },
    landscape: {
        name: 'All lying',
        says: 'Three pieces wider than they are tall, as most of the catalog is.',
        pieces: [
            ['Wide stone', stoneWide, medium],
            ['Landscape painting', paintingLandscape],
            ['Wide painting', paintingWide, long],
        ],
    },
    mixed: {
        name: 'Mixed',
        says: 'An upright piece, a wide one, a square one and a very wide one, with descriptions from none to the longest.',
        pieces: [
            ['Upright painting', paintingPortrait, long],
            ['Wide stone', stoneWide, short],
            ['Round stone', stoneRound],
            ['Wide painting', paintingWide, medium],
        ],
    },
    panorama: {
        name: 'Mixed, with a panorama',
        says: 'The hardest case: an unusually wide piece (3:1) beside an upright one and a square one.',
        pieces: [
            ['Painted egg', egg, medium],
            ['Panorama', panorama, short],
            ['Sand dollar', sandDollar, long],
            ['Landscape painting', paintingLandscape],
        ],
    },
};

const shows = {
    a: 'A, today',
    b: 'B, picker above',
    both: 'Both',
} as const;

function piecesOf(set: SampleSet, variant: string): FeaturedPieceData[] {
    return set.pieces.map(([title, image, summary], index) => ({
        slug: `sample-${variant}-${index}`,
        href: '#',
        title,
        summary,
        image: large(image),
        picture: large(image),
    }));
}

function Choice({
    label,
    options,
    current,
    href,
}: {
    label: string;
    options: Record<string, string>;
    current: string;
    href: (key: string) => string;
}) {
    return (
        <nav aria-label={label} className="flex flex-wrap gap-x-4 gap-y-1">
            <span className="text-muted-foreground">{label}:</span>
            {Object.entries(options).map(([key, name]) => (
                <SiteLink
                    key={key}
                    native
                    href={href(key)}
                    aria-current={key === current ? 'true' : undefined}
                    className={cn(
                        'text-link underline-offset-4 hover:underline aria-[current=true]:font-semibold aria-[current=true]:text-foreground',
                        focusRing,
                    )}
                >
                    {name}
                </SiteLink>
            ))}
        </nav>
    );
}

export default function StyleguideFeatured() {
    const { props, url } = useOwnPage();
    const { theme } = props;
    const asked = new URLSearchParams(url.split('?')[1] ?? '');
    const setKey = sets[asked.get('set') ?? ''] ? asked.get('set')! : 'mixed';
    const show =
        asked.get('show') === 'a' || asked.get('show') === 'b'
            ? (asked.get('show') as 'a' | 'b')
            : 'both';
    const set = sets[setKey];
    const address = (next: { set?: string; show?: string }) =>
        `${path}?${new URLSearchParams({
            theme: theme.slug,
            set: next.set ?? setKey,
            show: next.show ?? show,
        }).toString()}`;

    const variants = [
        {
            key: 'a',
            title: 'A. As it is today',
            says: 'The picture, the words, then the picker. The panel keeps one size whichever piece is shown.',
            narrow: 'fixed' as const,
        },
        {
            key: 'b',
            title: 'B. Picker above, panel follows the piece',
            says: 'The picker under “Featured”, then the picture, then the words. The picture’s place and the words take the height the shown piece needs.',
            narrow: 'adaptive' as const,
        },
    ].filter(({ key }) => show === 'both' || show === key);

    return (
        <>
            <Head title={`Featured panel comparison · ${theme.name}`} />
            <SiteLayout
                siteName={sampleSiteName}
                homeHref={address({})}
                nav={[{ label: 'Comparison', href: address({}) }]}
                header="solid"
                notice={
                    <div className="flex flex-col gap-2 border-b bg-background px-5 py-2.5 text-small sm:px-10 lg:px-20">
                        <h1 className="sr-only">Featured panel comparison</h1>
                        <p className="font-semibold">
                            Featured panel comparison · an experiment ·
                            placeholder content · not in production
                        </p>
                        <Choice
                            label="Pieces"
                            options={Object.fromEntries(
                                Object.entries(sets).map(([key, { name }]) => [
                                    key,
                                    name,
                                ]),
                            )}
                            current={setKey}
                            href={(key) => address({ set: key })}
                        />
                        <Choice
                            label="Show"
                            options={shows}
                            current={show}
                            href={(key) => address({ show: key })}
                        />
                    </div>
                }
            >
                <div className="flex flex-col gap-16 py-10">
                    <p className="mx-auto max-w-prose px-5 text-center text-small text-muted-foreground">
                        {set.says} The two arrangements differ only below the
                        desktop layout (1024 px); wider, they are the same.
                    </p>
                    {variants.map((variant) => (
                        <div
                            key={variant.key}
                            data-variant={variant.key}
                            className="flex flex-col gap-6"
                        >
                            <div className="mx-auto flex max-w-prose flex-col gap-1 px-5 text-center">
                                <h2 className="text-h3">{variant.title}</h2>
                                <p className="text-small text-muted-foreground">
                                    {variant.says}
                                </p>
                            </div>
                            <div className="px-4 sm:px-10 lg:px-24">
                                <FeaturedPieces
                                    key={setKey}
                                    id={`featured-${variant.key}`}
                                    narrow={variant.narrow}
                                    pieces={piecesOf(set, variant.key)}
                                />
                            </div>
                            <div
                                data-slot="after-featured"
                                className="flex flex-col items-center px-5 pt-4"
                            >
                                <SectionHeading
                                    id={`after-${variant.key}`}
                                    level={3}
                                    title="Find your way in"
                                    lead="Placeholder for what follows the panel on the home page."
                                    align="center"
                                />
                            </div>
                        </div>
                    ))}
                </div>
            </SiteLayout>
        </>
    );
}
