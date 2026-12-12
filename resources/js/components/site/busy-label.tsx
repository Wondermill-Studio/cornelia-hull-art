import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

type BusyLabelProps = {
    /** Whether this button's own press is on its way. */
    busy: boolean;
    /** What the button says meanwhile: "Adding…". */
    working: string;
    /** What it says otherwise. */
    children: ReactNode;
};

/**
 * The words of a buying button that says when its press is being sent
 * ("Add to cart" becomes "Adding…"), as the site's forms say "Sending…".
 *
 * Both sets of words are always there, one over the other, and only one
 * is shown: so the button is as wide as the wider of them and does not
 * change size when it is pressed. The hidden one is hidden from everyone
 * (`visibility`), so the button's name is always the words that show.
 */
export function BusyLabel({ busy, working, children }: BusyLabelProps) {
    return (
        <span className="grid justify-items-center">
            <span
                className={cn('col-start-1 row-start-1', busy && 'invisible')}
            >
                {children}
            </span>
            <span
                data-test="busy-label"
                className={cn('col-start-1 row-start-1', !busy && 'invisible')}
            >
                {working}
            </span>
        </span>
    );
}
