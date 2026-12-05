import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

type QuoteBlockProps = {
    /** The quotation itself, without quote marks. */
    children: ReactNode;
    /** Who said it, shown under the quote. */
    cite?: ReactNode;
    align?: 'start' | 'center';
    className?: string;
};

/** A short quotation in the heading font, e.g. on the About teaser. */
export function QuoteBlock({
    children,
    cite,
    align = 'center',
    className,
}: QuoteBlockProps) {
    return (
        <figure
            className={cn(
                'flex max-w-3xl flex-col gap-3',
                align === 'center' && 'mx-auto items-center text-center',
                className,
            )}
        >
            <blockquote className="font-heading text-lead text-balance italic">
                <p>{children}</p>
            </blockquote>
            {cite && (
                <figcaption className="text-small tracking-caps text-muted-foreground uppercase">
                    {cite}
                </figcaption>
            )}
        </figure>
    );
}
