import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

/**
 * The frame of a plain public page (Contact, a page of her own, the cart,
 * an order, a request…): one column of reading width, centred, with the
 * page's padding. It is named by the page's heading, `PageTitle`, which
 * every page inside it has.
 *
 * `className` changes the frame for one page (the request form of a series
 * starts nearer the top, under its breadcrumb); other attributes, such as
 * `data-state`, go to the `<article>`.
 */
export function PageFrame({ className, ...props }: ComponentProps<'article'>) {
    return (
        <article
            aria-labelledby="page-title"
            className={cn(
                'mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-12 pb-20 sm:px-10 lg:pt-20',
                className,
            )}
            {...props}
        />
    );
}

/** The heading of a page in a `PageFrame`: the one that names the frame. */
export function PageTitle({ className, ...props }: ComponentProps<'h1'>) {
    return (
        <h1
            id="page-title"
            className={cn('text-h1 text-balance', className)}
            {...props}
        />
    );
}
