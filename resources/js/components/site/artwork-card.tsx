import { ArtworkImage } from '@/components/site/artwork-image';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import type { ArtworkImageData, ArtworkStatus } from '@/types';

const statuses: Record<
    ArtworkStatus,
    { label: string; variant: 'default' | 'outline'; className?: string }
> = {
    available: { label: 'Available', variant: 'default' },
    'on-hold': { label: 'On hold', variant: 'outline' },
    sold: {
        label: 'Sold',
        variant: 'outline',
        className: 'border-transparent bg-muted text-muted-foreground',
    },
};

/** "Available", "On hold" or "Sold" as a small badge. */
export function StatusBadge({ status }: { status: ArtworkStatus }) {
    const { label, variant, className } = statuses[status];

    return (
        <Badge variant={variant} className={cn('text-caption', className)}>
            {label}
        </Badge>
    );
}

type ArtworkCardProps = {
    image: ArtworkImageData;
    title: string;
    /** e.g. "Painted stone" or "Framed painting · 2 faces". */
    medium?: string;
    year?: string | number;
    status?: ArtworkStatus;
    /** Already formatted, e.g. "$120". */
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
    status,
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
                {(status || price) && (
                    <div className="flex flex-wrap items-center gap-2.5">
                        {status && <StatusBadge status={status} />}
                        {price && (
                            <span className="text-small font-semibold">
                                {price}
                            </span>
                        )}
                    </div>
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
