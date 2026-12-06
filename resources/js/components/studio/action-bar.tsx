import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type ActionBarProps = {
    /** Left side: usually a <SaveState />. */
    status?: ReactNode;
    /** Right side: the primary button last, any quieter ones before it. */
    children?: ReactNode;
    /** Name of the region for screen readers. */
    label?: string;
    className?: string;
};

/**
 * The bar that holds the save state and the primary button. It sits at the
 * end of the form and stays in view at the bottom of the window while she
 * scrolls, in the same place on every screen. Put it last inside the form so
 * a submit button in it submits that form.
 *
 *     <ActionBar status={<SaveState status="saved" />}>
 *         <Button type="submit">Save</Button>
 *     </ActionBar>
 */
export function ActionBar({
    status,
    children,
    label = 'Saving',
    className,
}: ActionBarProps) {
    return (
        <div
            role="region"
            aria-label={label}
            data-slot="action-bar"
            className={cn(
                'sticky bottom-0 z-20 mt-10 flex min-h-20 flex-wrap items-center justify-between gap-x-6 gap-y-3 border-t border-border bg-background py-4',
                className,
            )}
        >
            <div className="min-w-0">{status}</div>
            <div className="ml-auto flex flex-wrap items-center gap-3 [&_[data-slot=button]]:text-base">
                {children}
            </div>
        </div>
    );
}
