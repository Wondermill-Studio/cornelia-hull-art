import { cn } from '@/lib/utils';

type TokenReadoutProps = {
    /** A custom property such as `--background`, or a property such as `font-family`. */
    property: string;
    /** Element to read from; defaults to the readout itself. */
    source?: (readout: HTMLElement) => Element | null;
    className?: string;
};

/**
 * Shows the value a property computes to on the page, so the styleguide
 * reports the live theme instead of repeating its values.
 */
export function TokenReadout({
    property,
    source,
    className,
}: TokenReadoutProps) {
    return (
        <code
            className={cn('font-mono text-caption break-all', className)}
            ref={(element) => {
                if (!element) {
                    return;
                }

                const target = source ? source(element) : element;

                element.textContent = target
                    ? getComputedStyle(target).getPropertyValue(property).trim()
                    : '';
            }}
        />
    );
}
