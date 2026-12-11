import type { ReactNode } from 'react';
import { useEffect, useRef } from 'react';
import { BusyLabel } from '@/components/site/busy-label';
import { focusRing } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

const linkStyle = cn('text-link underline-offset-4 hover:underline', focusRing);

type InlineConfirmProps = {
    /** The value of `data-test` on the whole block. */
    test: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** What is asked once the first press was made. */
    question: string;
    /** The words before the first press, and the press itself. */
    lead: string;
    ask: string;
    yes: string;
    no: string;
    busy: boolean;
    /** What "yes" says while it is being done: "Cancelling…". */
    working?: string;
    /** Whether it is this block's own "yes" that is being done. */
    doing?: boolean;
    onYes: () => void;
    children?: ReactNode;
};

/**
 * "Cancel this order", asked once more in the page itself before it is
 * done (a buyer's order page and a quote's page).
 *
 * Where a keyboard or a screen reader is: when the question opens, focus
 * moves to the answer that changes nothing, as in a dialog that asks
 * before something cannot be undone, and the question is read out
 * politely (it is in a live region that was already on the page). When
 * she keeps things as they are, focus goes back to where she pressed.
 */
export function InlineConfirm({
    test,
    open,
    onOpenChange,
    question,
    lead,
    ask,
    yes,
    no,
    busy,
    working,
    doing = busy,
    onYes,
}: InlineConfirmProps) {
    const keep = useRef<HTMLButtonElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    const wasOpen = useRef(false);

    useEffect(() => {
        if (open) {
            keep.current?.focus();
        } else if (wasOpen.current) {
            trigger.current?.focus();
        }

        wasOpen.current = open;
    }, [open]);

    return (
        <div
            data-test={test}
            className="flex flex-col border-t border-border pt-4"
        >
            <div aria-live="polite" data-test={`${test}-question`}>
                {open && <p className="pb-3 text-body">{question}</p>}
            </div>
            {open ? (
                <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                    <Button
                        type="button"
                        size="lg"
                        disabled={busy}
                        onClick={onYes}
                        className="text-small tracking-caps uppercase"
                    >
                        {working ? (
                            <BusyLabel busy={doing} working={working}>
                                {yes}
                            </BusyLabel>
                        ) : (
                            yes
                        )}
                    </Button>
                    <Button
                        ref={keep}
                        type="button"
                        variant="outline"
                        size="lg"
                        disabled={busy}
                        onClick={() => onOpenChange(false)}
                        className="text-small tracking-caps uppercase"
                    >
                        {no}
                    </Button>
                </div>
            ) : (
                <p className="text-small text-muted-foreground">
                    {lead}{' '}
                    <button
                        ref={trigger}
                        type="button"
                        onClick={() => onOpenChange(true)}
                        className={cn(linkStyle, 'cursor-pointer underline')}
                    >
                        {ask}
                    </button>
                </p>
            )}
        </div>
    );
}
