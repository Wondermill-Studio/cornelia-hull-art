import type { ReactElement, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';

export type ConfirmDialogProps = {
    /** A question in her words: "Move this piece to the trash?" */
    title: string;
    /** What will happen, and how to undo it. */
    description?: ReactNode;
    /** Shown under the description: a picture of what is asked about. */
    children?: ReactNode;
    /** Says what the button does: "Move to trash", never just "OK". */
    confirmLabel: string;
    /** The safe choice, focused when the dialog opens. */
    cancelLabel?: string;
    /**
     * What "yes" does. When it returns a promise (something the server has
     * to answer), the dialog stays open, says it is working and lets
     * nothing be pressed until the promise settles; then it closes.
     */
    onConfirm: () => unknown;
    /** "destructive" colours the confirm button; keep it for real losses. */
    tone?: 'default' | 'destructive';
    /** Disables both buttons while the action runs. */
    processing?: boolean;
    /** The button that opens the dialog. Leave out to control `open` yourself. */
    trigger?: ReactElement;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
};

/**
 * Asks before a consequential action. The safe choice has the focus, Escape
 * cancels, and the confirm button names the action. For forgiving actions,
 * follow it with an UndoMessage rather than a sterner warning.
 *
 * An action that waits for the server returns its promise from `onConfirm`:
 * the dialog then waits with it, its button turning and both buttons off,
 * so a press is never met with nothing (and never sent twice). Whatever
 * the answer, the dialog closes and the page says what happened.
 *
 *     <ConfirmDialog
 *         trigger={<Button variant="outline">Move to trash…</Button>}
 *         title="Move this piece to the trash?"
 *         description="It comes off the site. You can bring it back from Trash."
 *         confirmLabel="Move to trash"
 *         onConfirm={trash}
 *     />
 */
export function ConfirmDialog({
    title,
    description,
    children,
    confirmLabel,
    cancelLabel = 'Cancel',
    onConfirm,
    tone = 'default',
    processing = false,
    trigger,
    open: openProp,
    onOpenChange,
}: ConfirmDialogProps) {
    const [openState, setOpenState] = useState(false);
    const open = openProp ?? openState;
    const cancelRef = useRef<HTMLButtonElement>(null);
    const [waiting, setWaiting] = useState(false);
    const mounted = useRef(true);
    const busy = processing || waiting;

    useEffect(() => {
        mounted.current = true;

        return () => {
            mounted.current = false;
        };
    }, []);

    const setOpen = (value: boolean) => {
        // While the server is being asked, neither Escape, the cross nor
        // a press beside the dialog takes it away.
        if (!value && waiting) {
            return;
        }

        if (openProp === undefined) {
            setOpenState(value);
        }

        onOpenChange?.(value);
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            {trigger && <DialogTrigger asChild>{trigger}</DialogTrigger>}
            <DialogContent
                role="alertdialog"
                className="gap-6 sm:max-w-xl"
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    cancelRef.current?.focus();
                }}
            >
                <DialogHeader className="gap-3 pr-8 text-left">
                    <DialogTitle className="text-2xl leading-snug">
                        {title}
                    </DialogTitle>
                    {description ? (
                        <DialogDescription className="text-base text-muted-foreground">
                            {description}
                        </DialogDescription>
                    ) : (
                        <DialogDescription className="sr-only">
                            {confirmLabel}
                        </DialogDescription>
                    )}
                </DialogHeader>
                {children}
                <DialogFooter className="gap-3 [&_[data-slot=button]]:text-base">
                    <Button
                        ref={cancelRef}
                        type="button"
                        variant="outline"
                        size="lg"
                        disabled={busy}
                        onClick={() => setOpen(false)}
                    >
                        {cancelLabel}
                    </Button>
                    <Button
                        type="button"
                        size="lg"
                        variant={
                            tone === 'destructive' ? 'destructive' : 'default'
                        }
                        disabled={busy}
                        aria-busy={busy || undefined}
                        onClick={() => {
                            const answer = onConfirm();

                            if (answer instanceof Promise) {
                                setWaiting(true);

                                const done = () => {
                                    if (!mounted.current) {
                                        return;
                                    }

                                    setWaiting(false);

                                    if (openProp === undefined) {
                                        setOpenState(false);
                                    }

                                    onOpenChange?.(false);
                                };

                                answer.then(done, done);

                                return;
                            }

                            if (openProp === undefined) {
                                setOpen(false);
                            }
                        }}
                    >
                        {busy && <Spinner />}
                        {confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
