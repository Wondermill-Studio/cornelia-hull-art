import type { ReactNode } from 'react';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { cn } from '@/lib/utils';

/** Pebble outlines behind the illustration (300 × 280). */
const pebbles = [
    'M263.6 103.3 Q284.5 145.0 269.4 191.9 Q254.3 238.8 202.1 246.5 Q150.0 254.2 104.4 240.7 Q58.7 227.2 29.3 186.1 Q-0.0 145.0 25.2 100.2 Q50.4 55.4 100.2 44.2 Q150.0 33.1 196.4 47.3 Q242.7 61.5 263.6 103.3 Z',
    'M262.8 102.9 Q282.1 145.0 261.1 185.6 Q240.2 226.1 195.1 242.1 Q150.0 258.0 97.5 248.7 Q45.0 239.5 28.4 192.3 Q11.8 145.0 30.8 99.9 Q49.8 54.9 99.9 38.1 Q150.0 21.3 196.7 41.1 Q243.5 60.9 262.8 102.9 Z',
    'M263.6 105.8 Q290.1 145.0 262.9 183.6 Q235.7 222.1 192.8 241.5 Q150.0 261.0 105.0 243.5 Q60.0 226.0 33.5 185.5 Q6.9 145.0 28.5 100.1 Q50.1 55.1 100.1 33.5 Q150.0 11.9 193.5 39.3 Q237.0 66.7 263.6 105.8 Z',
] as const;

type CategoryCardProps = {
    name: string;
    href: string;
    /** Number of pieces; shown as "106 pieces". */
    count?: number;
    /** Replaces the "106 pieces" line. */
    countLabel?: string;
    /**
     * Shown on the pebble, e.g. `<ArtworkImage fit="contain" image={…} />`
     * with an empty alt: the link is already named by the category.
     */
    illustration?: ReactNode;
    /** Which pebble outline to draw behind it: 0, 1 or 2. */
    shape?: 0 | 1 | 2;
    className?: string;
};

/** A way into the gallery: a category with its piece count. */
export function CategoryCard({
    name,
    href,
    count,
    countLabel,
    illustration,
    shape = 0,
    className,
}: CategoryCardProps) {
    const countText =
        countLabel ??
        (count === undefined
            ? undefined
            : `${count} ${count === 1 ? 'piece' : 'pieces'}`);

    return (
        <SiteLink
            href={href}
            className={cn(
                'group flex flex-col items-center gap-3.5 rounded-panel text-center text-foreground',
                focusRing,
                className,
            )}
        >
            <span className="relative block aspect-[15/14] w-full max-w-75">
                <svg
                    viewBox="0 0 300 280"
                    aria-hidden="true"
                    className="absolute inset-0 size-full fill-muted"
                >
                    <path d={pebbles[shape]} />
                </svg>
                {illustration && (
                    <span className="absolute inset-x-[17%] inset-y-[13.5%] flex items-center justify-center motion-safe:transition-transform motion-safe:group-hover:-translate-y-1">
                        {illustration}
                    </span>
                )}
            </span>
            <span className="font-heading text-h3 underline-offset-4 group-hover:underline">
                {name}
            </span>
            {countText && (
                <span className="text-small tracking-caps text-muted-foreground uppercase">
                    {countText}
                </span>
            )}
        </SiteLink>
    );
}
