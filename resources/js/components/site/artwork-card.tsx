import { ArtworkImage } from '@/components/site/artwork-image';
import { CommerceFlags } from '@/components/site/commerce-flags';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import type { ArtworkImageData, OriginalFlag, PrintFlag } from '@/types';

type ArtworkCardProps = {
    image: ArtworkImageData;
    title: string;
    /** e.g. "Painted stone" or "Framed painting · 2 faces". */
    medium?: string;
    year?: string | number;
    /** The original: for sale (with its price), on hold or sold. */
    original?: OriginalFlag;
    /** Prints that can be bought now, with their lowest price. */
    print?: PrintFlag;
    /**
     * A price that is not an original's or a print's, already formatted:
     * a made-to-order series' "From $85".
     */
    price?: string;
    /** Makes the whole card a link. */
    href?: string;
    /**
     * `tile` (default): on a tile, for frosted panels. `plain`: image and
     * caption straight on the page.
     */
    surface?: 'tile' | 'plain';
    loading?: 'lazy' | 'eager';
    className?: string;
};

/**
 * An artwork in a gallery: the whole image, its title and whatever else is
 * known about it. Anything left out is simply not shown.
 */
export function ArtworkCard({
    image,
    title,
    medium,
    year,
    original,
    print,
    price,
    href,
    surface = 'tile',
    loading,
    className,
}: ArtworkCardProps) {
    const meta = [medium, year].filter(Boolean).join(' · ');

    const card = (
        <figure
            className={cn(
                'flex flex-col gap-2.5',
                surface === 'tile' && 'rounded-tile bg-tile p-3 sm:p-4',
                !href && className,
            )}
        >
            <ArtworkImage image={image} loading={loading} />
            <figcaption className="flex flex-col gap-2">
                <div className="flex flex-wrap items-baseline justify-between gap-x-2.5 gap-y-0.5">
                    <span
                        className={cn(
                            'font-heading text-h4',
                            href && 'underline-offset-4 group-hover:underline',
                        )}
                    >
                        {title}
                    </span>
                    {meta && (
                        <span className="text-small text-muted-foreground">
                            {meta}
                        </span>
                    )}
                </div>
                <CommerceFlags original={original} print={print} />
                {price && (
                    <span className="text-small font-semibold">{price}</span>
                )}
            </figcaption>
        </figure>
    );

    if (!href) {
        return card;
    }

    return (
        <SiteLink
            href={href}
            className={cn('group block rounded-tile', focusRing, className)}
        >
            {card}
        </SiteLink>
    );
}
