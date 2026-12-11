import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * One titled part of a record's screen (an order, a request): a section
 * named by its own heading.
 */
export function Section({
    id,
    title,
    children,
    className,
}: {
    id: string;
    title: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section aria-labelledby={id} className={cn('grid gap-4', className)}>
            <h2 id={id} className="text-2xl font-semibold">
                {title}
            </h2>
            {children}
        </section>
    );
}
