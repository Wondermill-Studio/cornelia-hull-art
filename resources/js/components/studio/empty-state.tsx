import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type EmptyStateProps = {
    title: string;
    description?: ReactNode;
    icon?: LucideIcon;
    /** What she can do about it, if there is something: a button or link. */
    action?: ReactNode;
    /** Heading level of the title; 2 by default. */
    level?: 2 | 3;
    className?: string;
};

/**
 * What a list or section shows when there is nothing in it: a calm sentence
 * rather than a blank space.
 *
 *     <EmptyState icon={Palette} title="No pieces yet" description="When you add a piece, it will be listed here." />
 */
export function EmptyState({
    title,
    description,
    icon: Icon,
    action,
    level = 2,
    className,
}: EmptyStateProps) {
    const Heading = level === 2 ? 'h2' : 'h3';

    return (
        <div
            data-slot="empty-state"
            className={cn(
                'flex flex-col items-center rounded-xl border-2 border-dashed border-border px-6 py-12 text-center',
                className,
            )}
        >
            {Icon && (
                <div className="mb-4 rounded-full bg-muted p-4">
                    <Icon
                        aria-hidden="true"
                        className="size-8 text-muted-foreground"
                    />
                </div>
            )}
            <Heading className="text-xl font-semibold">{title}</Heading>
            {description && (
                <p className="mt-2 max-w-prose text-base text-muted-foreground">
                    {description}
                </p>
            )}
            {action && <div className="mt-6">{action}</div>}
        </div>
    );
}
