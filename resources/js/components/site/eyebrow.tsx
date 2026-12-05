import { Slot } from '@radix-ui/react-slot';
import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

type EyebrowProps = ComponentProps<'p'> & {
    /** Render the child element instead of a <p>, e.g. a <span>. */
    asChild?: boolean;
};

/**
 * The small spaced capitals above a heading ("Featured", "From the
 * worktable"), in the theme's eyebrow colour. Pass `text-foreground` in
 * className where it sits on scenery.
 */
export function Eyebrow({
    asChild = false,
    className,
    ...props
}: EyebrowProps) {
    const Comp = asChild ? Slot : 'p';

    return (
        <Comp
            className={cn(
                'text-caption font-semibold tracking-eyebrow text-eyebrow uppercase',
                className,
            )}
            {...props}
        />
    );
}
