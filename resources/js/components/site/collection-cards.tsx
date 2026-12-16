import { ArtworkThumbnail } from '@/components/site/artwork-thumbnail';
import { CategoryCard } from '@/components/site/category-card';
import { cn } from '@/lib/utils';
import type { PublicImage } from '@/types';

export type HomeCollection = {
    name: string;
    href: string;
    count: number;
    image?: PublicImage;
};

/** How many cards lie side by side: on a phone, from `sm`, and from `xl`. */
type Across = { phone: 1 | 2; sm: 1 | 2 | 3; xl: 1 | 2 | 3 | 4 };

/**
 * One, two and three collections share one row, under one another on a
 * phone. From four on they are rows: two to a row on a phone, so that the
 * page stays short; three from `sm`, but four as two and two, never three
 * and one; and from `xl` four or three to a row, whichever leaves the last
 * row fuller (five are three and two, six two threes, seven four and three).
 */
export function collectionsAcross(count: number): Across {
    if (count <= 3) {
        const across = Math.max(count, 1) as 1 | 2 | 3;

        return { phone: 1, sm: across, xl: across };
    }

    const missing = (across: number) => (across - (count % across)) % across;

    return {
        phone: 2,
        sm: count === 4 ? 2 : 3,
        xl: missing(4) <= missing(3) ? 4 : 3,
    };
}

/*
 * A card's share of its row, less the gaps. The half pixel is given away so
 * that rounding never sends the last card of a full row to the next.
 */
const widths = {
    phone: { 1: 'w-full', 2: 'w-[calc((100%-1rem)/2-0.5px)]' },
    sm: {
        1: 'sm:w-full',
        2: 'sm:w-[calc((100%-1.5rem)/2-0.5px)]',
        3: 'sm:w-[calc((100%-3rem)/3-0.5px)]',
    },
    xl: {
        1: 'xl:w-full',
        2: 'xl:w-[calc((100%-1.5rem)/2-0.5px)]',
        3: 'xl:w-[calc((100%-3rem)/3-0.5px)]',
        4: 'xl:w-[calc((100%-4.5rem)/4-0.5px)]',
    },
} as const;

/**
 * The width a collection's picture is drawn at on its pebble, by the width
 * of the window, for its `sizes`: two thirds (66%) of the card
 * (CategoryCard's inset), and the card is 300 pixels wide unless its share
 * of the row is less: the window less the section's padding and the gaps.
 * The picture is shown whole inside that place, so an upright one is
 * narrower still.
 */
function pictureSizes({ phone, sm, xl }: Across): string {
    return [
        xl === 4 && '(min-width: 1432px) 198px',
        xl === 4 && '(min-width: 1280px) calc((100vw - 232px) * 0.165)',
        sm === 3 && '(min-width: 1108px) 198px',
        sm === 3 && '(min-width: 1024px) calc((100vw - 208px) * 0.22)',
        sm === 3 && '(min-width: 640px) calc((100vw - 128px) * 0.22)',
        sm === 2 && '(min-width: 704px) 198px',
        sm === 2 && '(min-width: 640px) calc((100vw - 104px) * 0.33)',
        phone === 2 && '(max-width: 639px) calc((100vw - 56px) * 0.33)',
        '198px',
    ]
        .filter(Boolean)
        .join(', ');
}

/**
 * The home page's collections as pebbles, however many she shows there
 * (D-305). Cards keep one size and one distance from each other whatever
 * their number: two stand as near as two of three do, not at the far sides
 * of the page. A last row that is not full is centred under the others.
 */
export function CollectionCards({
    collections,
}: {
    collections: HomeCollection[];
}) {
    const across = collectionsAcross(collections.length);
    const sizes = pictureSizes(across);

    return (
        <ul
            data-slot="collection-cards"
            className={cn(
                'flex w-full max-w-7xl flex-wrap justify-center gap-x-4 gap-y-10 sm:gap-x-6 sm:gap-y-12',
                // Two to a row: two of the three columns of the full width.
                across.sm === 2 && 'sm:max-w-[53rem]',
                across.sm === 2 && across.xl === 4 && 'xl:max-w-7xl',
            )}
        >
            {collections.map((collection, index) => (
                <li
                    key={collection.href}
                    className={cn(
                        'flex justify-center',
                        widths.phone[across.phone],
                        widths.sm[across.sm],
                        widths.xl[across.xl],
                    )}
                >
                    <CategoryCard
                        name={collection.name}
                        count={collection.count}
                        href={collection.href}
                        shape={(index % 3) as 0 | 1 | 2}
                        illustration={
                            collection.image ? (
                                <ArtworkThumbnail
                                    fit="contain"
                                    thumbnail={{
                                        ...collection.image,
                                        alt: '',
                                    }}
                                    sizes={sizes}
                                />
                            ) : undefined
                        }
                        className="w-full max-w-75"
                    />
                </li>
            ))}
        </ul>
    );
}
