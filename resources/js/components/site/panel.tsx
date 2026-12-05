import { Slot } from '@radix-ui/react-slot';
import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

type PanelProps = ComponentProps<'div'> & {
    /**
     * `glass`: frosted, for panels over scenery (the featured panel, the
     * gallery). `solid`: an opaque card ("Turn it over").
     */
    variant?: 'glass' | 'solid';
    /** Render the child element (e.g. a <section>) instead of a <div>. */
    asChild?: boolean;
};

/**
 * The large rounded panel of the public site. Comes with roomy padding;
 * override it with className (e.g. `p-4`).
 */
export function Panel({
    variant = 'glass',
    asChild = false,
    className,
    ...props
}: PanelProps) {
    const Comp = asChild ? Slot : 'div';

    return (
        <Comp
            data-variant={variant}
            className={cn(
                'rounded-panel border p-5 sm:p-10 lg:p-14',
                variant === 'glass'
                    ? 'border-glass-border bg-glass backdrop-blur-glass'
                    : 'border-border bg-card text-card-foreground',
                className,
            )}
            {...props}
        />
    );
}
