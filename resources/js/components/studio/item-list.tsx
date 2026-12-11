import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type ItemListProps = {
    /** Name of the list for screen readers, e.g. "Pieces". */
    label: string;
    children: ReactNode;
    className?: string;
};

/**
 * A plain list of things (pieces, pages, drafts) with generous rows.
 *
 *     <ItemList label="Pieces">
 *         {pieces.map((piece) => (
 *             <ItemListRow key={piece.id} title={piece.title} meta="Changed 2 days ago"
 *                 aside={<StatusLabel … />} />
 *         ))}
 *     </ItemList>
 */
export function ItemList({ label, children, className }: ItemListProps) {
    return (
        <ul
            aria-label={label}
            data-slot="item-list"
            className={cn(
                'divide-y divide-border rounded-xl border border-border bg-card text-card-foreground',
                className,
            )}
        >
            {children}
        </ul>
    );
}

export type ItemListRowProps = {
    title: ReactNode;
    /** Quieter words under the title, such as when it last changed. */
    meta?: ReactNode;
    /** On the right: a status label, a count… */
    aside?: ReactNode;
    /**
     * Makes the whole row a link to this address. Leave it out until the
     * screen it leads to exists (work packages 7 and 9 add edit screens).
     */
    href?: string;
    /** De-emphasises the title, e.g. for "Untitled piece". */
    placeholderTitle?: boolean;
    /** Something under the row across its full width, such as a rename form. */
    children?: ReactNode;
};

export function ItemListRow({
    title,
    meta,
    aside,
    href,
    placeholderTitle = false,
    children,
}: ItemListRowProps) {
    const titleClass = cn(
        'text-lg font-semibold',
        placeholderTitle && 'font-medium text-muted-foreground italic',
    );

    return (
        <li
            data-slot="item-list-row"
            className={cn(
                'relative flex min-h-16 flex-wrap items-center justify-between gap-x-6 gap-y-2 px-5 py-4',
                href && 'focus-within:bg-accent hover:bg-accent',
            )}
        >
            {/* The words take what room the row has and wrap inside it,
                so what stands on the right (a status, a button) keeps
                one place down the whole list. Only where the row is too
                narrow for both does it move underneath. */}
            <div className="min-w-0 flex-[1_1_8rem]">
                {href ? (
                    <Link
                        href={href}
                        className={cn(
                            titleClass,
                            'rounded-sm outline-none after:absolute after:inset-0 focus-visible:ring-[3px] focus-visible:ring-ring',
                        )}
                    >
                        {title}
                    </Link>
                ) : (
                    <p className={titleClass}>{title}</p>
                )}
                {meta && (
                    <p className="text-base text-muted-foreground">{meta}</p>
                )}
            </div>
            {aside && <div className="shrink-0">{aside}</div>}
            {children && <div className="w-full">{children}</div>}
        </li>
    );
}
