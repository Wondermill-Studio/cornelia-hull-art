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
 * On a phone the bar takes only the room it needs: while every button in
 * it is switched off (nothing to save, nothing to discard) it shows the
 * state alone, and two buttons sit side by side under the state, sharing
 * the width, instead of one above the other.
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
                'sticky bottom-0 z-20 mt-10 flex min-h-20 flex-wrap items-center justify-between gap-x-6 gap-y-3 border-t border-border bg-background py-4 max-sm:min-h-16 max-sm:py-3',
                className,
            )}
        >
            <div className="min-w-0">{status}</div>
            <div
                data-slot="action-bar-buttons"
                className={cn(
                    'ml-auto flex flex-wrap items-center gap-3 [&_[data-slot=button]]:text-base',
                    // A phone: nothing to press, nothing shown.
                    'max-sm:[&:not(:has(button:not(:disabled),a[href]))]:hidden',
                    // A phone: two or more share one row under the state.
                    'max-sm:[&:has(>:nth-child(2))]:w-full max-sm:[&:has(>:nth-child(2))_[data-slot=button]]:px-3 max-sm:[&:has(>:nth-child(2))>*]:flex-1',
                )}
            >
                {children}
            </div>
        </div>
    );
}
